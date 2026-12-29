<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { payrollQueryId } from '@/pages/payroll/payrollAgendaLinks'
import { personalNumberLabel } from '@/pages/payroll/employmentLifecycleUi'
import { revealField } from '@/utils/revealField'
import { useI18n } from 'vue-i18n'
import {
  payrollApi,
  type PayrollInstitutionAccount,
  type PayrollRiskySavingsEvidencePayload,
  type PayrollRiskySavingsItem,
  type PayrollRiskySavingsRiskFactor,
} from '@/api/payroll'
import { payrollPersonOptions } from '@/components/payroll/payrollPersonOptions'
import PayrollPersonSearchSelect from '@/components/payroll/PayrollPersonSearchSelect.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { apiErrorMessage } from '@/api/errors'
import { formatDate, formatMoneyMinor } from '@/composables/useFormat'
import { btnFilled, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import DateInput from '@/components/ui/DateInput.vue'

interface EmploymentOption {
  employment_id: number
  employee_id: number
  full_name: string
  code: string
  relation_type: string
}

const props = defineProps<{
  period: string
  employments: EmploymentOption[]
}>()

const { t } = useI18n()
const route = useRoute()
const panelRoot = ref<HTMLElement | null>(null)
let loadedPeriod: string | null = null
let selectedQuery = ''
let loadSequence = 0
const auth = useAuthStore()
const toast = useToast()
const loading = ref(false)
const saving = ref(false)
const failed = ref(false)
const items = ref<PayrollRiskySavingsItem[]>([])
const institutionAccounts = ref<PayrollInstitutionAccount[]>([])
const minimumEighths = ref(24)
const rateBasisPoints = ref(400)
const employeeId = ref<number | null>(null)
const employmentId = ref<number | null>(null)
const sourceEvidenceId = ref<number | null>(null)
const rowVersion = ref<number | null>(null)
const riskFactor = ref<PayrollRiskySavingsRiskFactor>('vibration')
const fullEightHourShifts = ref(0)
const otherShiftStartedHours = ref(0)
const rightClaimedOn = ref('')
const employeeInformedOn = ref('')
const pensionCompany = ref('')
const institutionAccountId = ref<number | null>(null)
const productReference = ref('')
const variableSymbol = ref('')
const specificSymbol = ref('')
const paymentMessage = ref('')
const evidenceReference = ref('')

const canWrite = computed(() => auth.canWrite('payroll.inputs.write'))
const canApprove = computed(() => auth.canWrite('payroll.approve'))
const people = computed(() => payrollPersonOptions(props.employments))
const employmentOptions = computed(() => props.employments
  .filter(item => item.employee_id === employeeId.value)
  .map(item => ({
    value: item.employment_id,
    label: item.code,
  })))
const paymentTargetOptions = computed(() => institutionAccounts.value
  .filter(account => account.institution_type === 'other_recipient'
    && account.currency_code === 'CZK')
  .map(account => ({
    value: account.id,
    label: `${account.institution_name} · ${account.bank_account_masked}`,
  })))
const riskFactorOptions = computed(() => ([
  'vibration', 'cold', 'heat', 'dynamic_physical_load',
] as PayrollRiskySavingsRiskFactor[]).map(value => ({
  value,
  label: t(`payroll.risky_savings.risk_factor.${value}`),
})))
const qualifyingEighths = computed(() =>
  Math.max(0, Math.trunc(fullEightHourShifts.value)) * 8
  + Math.max(0, Math.trunc(otherShiftStartedHours.value)))
const formValid = computed(() =>
  employmentId.value !== null
  && institutionAccountId.value !== null
  && rightClaimedOn.value !== ''
  && productReference.value.trim() !== '')

/**
 * Co ještě chybí, aby šlo uložit — pojmenovaná POLE, ne jen šedé tlačítko.
 *
 * Why: obě tlačítka visela na `formValid`, ale pod nimi nebylo ani slovo o
 * tom, který ze čtyř údajů schází. Formulář má patnáct polí ve čtyřech
 * sloupcích, takže „ono to nejde" znamenalo hledat naslepo.
 *
 * Proč zrovna tahle čtyři jsou povinná (ostatní pole zůstávají nepovinná):
 * vztah a cílový účet určují, KOMU a KAM se příspěvek pošle, datum uplatnění
 * je zákonný začátek nároku (§ 15a zákona o pojistném) a označení produktu je
 * to jediné, podle čeho penzijní společnost platbu spáruje se smlouvou.
 */
const missingFields = computed<string[]>(() => {
  const missing: string[] = []
  if (employmentId.value === null) missing.push(t('payroll.risky_savings.employment'))
  if (institutionAccountId.value === null) missing.push(t('payroll.risky_savings.payment_target'))
  if (rightClaimedOn.value === '') missing.push(t('payroll.risky_savings.claimed_on'))
  if (productReference.value.trim() === '') missing.push(t('payroll.risky_savings.product_reference'))
  return missing
})

/** Píše se do rozdělaného záznamu, nebo se zakládá nový? */
const isEditing = computed(() => sourceEvidenceId.value !== null)

function selectEmployee(value: number | null): void {
  employeeId.value = value
  employmentId.value = props.employments.find(item =>
    item.employee_id === value)?.employment_id ?? null
}

/**
 * Zpátky na prázdný formulář.
 *
 * Why: po kliknutí na „Upravit" se panel zamkl do editace konkrétního záznamu
 * (`sourceEvidenceId` + `row_version`) a NIC z toho nevedlo ven — další
 * uložení by přepsalo cizí záznam. Jediné východisko bylo znovu načíst
 * stránku, čímž se rozepsané ztratilo.
 */
function startNew(): void {
  sourceEvidenceId.value = null
  rowVersion.value = null
  employeeId.value = null
  employmentId.value = null
  riskFactor.value = 'vibration'
  fullEightHourShifts.value = 0
  otherShiftStartedHours.value = 0
  rightClaimedOn.value = ''
  employeeInformedOn.value = ''
  pensionCompany.value = ''
  institutionAccountId.value = null
  productReference.value = ''
  variableSymbol.value = ''
  specificSymbol.value = ''
  paymentMessage.value = ''
  evidenceReference.value = ''
}

function edit(item: PayrollRiskySavingsItem): void {
  const employment = props.employments.find(option =>
    option.employment_id === item.employment_id)
  employeeId.value = employment?.employee_id ?? null
  employmentId.value = item.employment_id
  sourceEvidenceId.value = item.id
  rowVersion.value = item.row_version
  riskFactor.value = item.risk_factor
  fullEightHourShifts.value = Math.floor(item.qualifying_shift_eighths / 8)
  otherShiftStartedHours.value = item.qualifying_shift_eighths % 8
  rightClaimedOn.value = item.right_claimed_on
  employeeInformedOn.value = item.employee_informed_on ?? ''
  pensionCompany.value = item.pension_company
  institutionAccountId.value = item.institution_account_id
  productReference.value = item.product_reference
  variableSymbol.value = item.variable_symbol ?? ''
  specificSymbol.value = item.specific_symbol ?? ''
  paymentMessage.value = item.payment_message ?? ''
  evidenceReference.value = item.evidence_reference ?? ''
}

function payload(approve: boolean): PayrollRiskySavingsEvidencePayload | null {
  if (!formValid.value
    || employmentId.value === null
    || institutionAccountId.value === null) return null
  return {
    employment_id: employmentId.value,
    period: props.period,
    source_evidence_id: sourceEvidenceId.value,
    row_version: rowVersion.value,
    risk_factor: riskFactor.value,
    qualifying_shift_eighths: qualifyingEighths.value,
    right_claimed_on: rightClaimedOn.value,
    employee_informed_on: employeeInformedOn.value || null,
    pension_company: pensionCompany.value.trim(),
    institution_account_id: institutionAccountId.value,
    product_reference: productReference.value.trim(),
    variable_symbol: variableSymbol.value.trim() || null,
    specific_symbol: specificSymbol.value.trim() || null,
    payment_message: paymentMessage.value.trim() || null,
    evidence_reference: evidenceReference.value.trim() || null,
    approve,
  }
}

async function applyQuerySelection(): Promise<void> {
  if (loading.value || failed.value || loadedPeriod !== props.period) return
  const requestedEmployment = payrollQueryId(route.query, 'employment')
  const requestedPerson = payrollQueryId(route.query, 'person')
  if (route.query.employment !== undefined && requestedEmployment === null) return
  if (route.query.person !== undefined && requestedPerson === null) return
  if (requestedEmployment === null && requestedPerson === null) return
  const signature = `${props.period}:${requestedPerson}:${requestedEmployment}`
  if (signature === selectedQuery) return
  const matches = props.employments.filter(option =>
    (requestedEmployment === null || option.employment_id === requestedEmployment)
    && (requestedPerson === null || option.employee_id === requestedPerson))
  if (matches.length === 0) return
  const option = matches.length === 1 ? matches[0] : null
  const existing = option === null ? [] : items.value.filter(item => item.employment_id === option.employment_id)
  if (existing.length > 1) return
  startNew()
  if (existing.length === 1) {
    edit(existing[0])
  } else {
    employeeId.value = matches[0].employee_id
    employmentId.value = option?.employment_id ?? null
  }
  selectedQuery = signature
  await nextTick()
  const root = panelRoot.value
  if (root?.isConnected) revealField('[data-testid="risky-query-target"]', root)
}

async function load(): Promise<void> {
  const sequence = ++loadSequence
  const period = props.period
  loading.value = true
  failed.value = false
  try {
    const [result, accounts] = await Promise.all([
      payrollApi.riskySavings(period),
      payrollApi.institutionAccounts(paymentTargetEffectiveOn()),
    ])
    if (sequence !== loadSequence || period !== props.period) return
    items.value = result.items
    loadedPeriod = period
    institutionAccounts.value = accounts
    minimumEighths.value = result.minimum_shift_eighths
    rateBasisPoints.value = result.rate_basis_points
  } catch (error: unknown) {
    if (sequence !== loadSequence) return
    failed.value = true
    toast.error(apiErrorMessage(error, t('payroll.risky_savings.load_failed')))
  } finally {
    if (sequence === loadSequence) {
      loading.value = false
      await applyQuerySelection()
    }
  }
}

/*
 * Poslední den vykazovaného měsíce — podle něj se vybírají účinné účty
 * institucí.
 *
 * `Date.UTC` bere měsíc od NULY, ale `month` sem přichází od jedničky
 * (`2026-08` → 8). S `month + 1` proto vycházel poslední den měsíce
 * NÁSLEDUJÍCÍHO: za srpen 30. 9. místo 31. 8. Nabídka pak mohla obsahovat
 * účet, který v daném období ještě neplatil, nebo naopak zamlčet ten, který
 * uprostřed měsíce skončil — a vybraný účet jde do evidence jako cíl platby.
 *
 * Nultý den měsíce `month` je poslední den měsíce `month - 1` v nulovém
 * indexování, tedy poslední den toho našeho.
 */
function paymentTargetEffectiveOn(): string {
  const [year, month] = props.period.split('-').map(Number)
  return new Date(Date.UTC(year, month, 0)).toISOString().slice(0, 10)
}

function selectPaymentTarget(value: string | number | null): void {
  institutionAccountId.value = typeof value === 'number' ? value : null
  const account = institutionAccounts.value.find(item => item.id === value)
  if (account === undefined) return
  pensionCompany.value = account.institution_name
  variableSymbol.value = account.variable_symbol ?? variableSymbol.value
  specificSymbol.value = account.specific_symbol ?? specificSymbol.value
}

function selectRiskFactor(value: string | number | null): void {
  if (typeof value === 'string') {
    riskFactor.value = value as PayrollRiskySavingsRiskFactor
  }
}

async function save(approve: boolean): Promise<void> {
  const request = payload(approve)
  if (request === null) return
  saving.value = true
  try {
    await payrollApi.saveRiskySavingsEvidence(request)
    await load()
    toast.success(t(approve
      ? 'payroll.risky_savings.approved'
      : 'payroll.risky_savings.draft_saved'))
  } catch (error: unknown) {
    toast.error(apiErrorMessage(error, t('payroll.risky_savings.save_failed')))
  } finally {
    saving.value = false
  }
}

watch(() => props.period, () => {
  loadedPeriod = null
  selectedQuery = ''
  startNew()
  void load()
})
watch(() => [route.query.person, route.query.employment], () => { void applyQuerySelection() })
watch(() => props.employments, () => { void applyQuerySelection() }, { deep: true })
onMounted(load)
</script>

<template>
  <section ref="panelRoot" class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6" data-testid="risky-savings-panel">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div class="max-w-3xl">
        <h2 class="text-lg font-semibold text-neutral-900">{{ t('payroll.risky_savings.title') }}</h2>
        <p class="mt-1 text-sm text-neutral-500">
          {{ t('payroll.risky_savings.hint', { rate: rateBasisPoints / 100 }) }}
        </p>
      </div>
      <p class="mt-2 text-xs text-neutral-500">
        {{ t('payroll.risky_savings.payment_flow') }}
      </p>
      <span class="rounded-full bg-payroll-50 px-3 py-1 text-xs font-medium text-payroll-700">
        {{ t('payroll.risky_savings.threshold', { eighths: minimumEighths }) }}
      </span>
    </div>

    <div v-if="canWrite || canApprove" class="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <div>
        <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.risky_savings.employee') }}</span>
        <PayrollPersonSearchSelect
          :model-value="employeeId"
          :candidates="people"
          :label="t('payroll.risky_savings.employee')"
          :clearable="false"
          @update:model-value="selectEmployee"
        />
      </div>
      <label class="block">
        <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.risky_savings.risk_factor_label') }}</span>
        <SearchableSelect
          :model-value="riskFactor"
          :options="riskFactorOptions"
          :clearable="false"
          accent="payroll"
          @update:model-value="selectRiskFactor"
        />
      </label>
      <label class="block" data-testid="risky-query-target">
        <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.risky_savings.employment') }}</span>
        <SearchableSelect
          :model-value="employmentId"
          :options="employmentOptions"
          :clearable="false"
          accent="payroll"
          @update:model-value="employmentId = $event"
        />
      </label>
      <label class="block">
        <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.risky_savings.full_shifts') }}</span>
        <input v-model.number="fullEightHourShifts" data-testid="risky-full-shifts" type="number" min="0" max="310" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
      </label>
      <label class="block">
        <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.risky_savings.other_hours') }}</span>
        <input v-model.number="otherShiftStartedHours" data-testid="risky-other-hours" type="number" min="0" max="2480" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
      </label>
      <label class="block">
        <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.risky_savings.claimed_on') }}</span>
        <DateInput v-model="rightClaimedOn" data-testid="risky-claimed-on" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm" />
      </label>
      <label class="block">
        <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.risky_savings.informed_on') }}</span>
        <DateInput v-model="employeeInformedOn" data-testid="risky-informed-on" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm" />
        <span v-if="employeeInformedOn === ''" class="mt-1 block text-xs text-warning-700">{{ t('payroll.risky_savings.informed_warning') }}</span>
      </label>
      <label class="block">
        <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.risky_savings.pension_company') }}</span>
        <input v-model="pensionCompany" data-testid="risky-company" readonly class="h-9 w-full rounded-md border border-neutral-300 bg-neutral-50 px-3 text-sm text-neutral-700">
      </label>
      <label class="block">
        <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.risky_savings.payment_target') }}</span>
        <SearchableSelect
          :model-value="institutionAccountId"
          :options="paymentTargetOptions"
          :clearable="false"
          accent="payroll"
          @update:model-value="selectPaymentTarget"
        />
        <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.risky_savings.payment_target_help') }}</span>
      </label>
      <label class="block">
        <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.risky_savings.product_reference') }}</span>
        <input v-model="productReference" data-testid="risky-product" maxlength="190" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
      </label>
      <label class="block">
        <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.risky_savings.variable_symbol') }}</span>
        <input v-model="variableSymbol" data-testid="risky-variable-symbol" inputmode="numeric" maxlength="10" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
      </label>
      <label class="block">
        <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.risky_savings.specific_symbol') }}</span>
        <input v-model="specificSymbol" inputmode="numeric" maxlength="10" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
      </label>
      <label class="block">
        <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.risky_savings.payment_message') }}</span>
        <input v-model="paymentMessage" maxlength="190" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
      </label>
      <label class="block sm:col-span-2 xl:col-span-4">
        <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.risky_savings.evidence_reference') }}</span>
        <input v-model="evidenceReference" maxlength="500" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
      </label>
    </div>
    <p class="mt-2 text-xs text-neutral-500">{{ t('payroll.risky_savings.shift_help', { eighths: qualifyingEighths }) }}</p>
    <!-- Vypnuté tlačítko musí říct, CO mu chybí — jinak je to hádanka nad
         patnácti poli. -->
    <p
      v-if="(canWrite || canApprove) && missingFields.length > 0"
      class="mt-2 text-xs text-warning-700"
      data-testid="risky-missing-fields"
    >
      {{ t('payroll.risky_savings.missing_fields', { fields: missingFields.join(', ') }) }}
    </p>
    <div class="mt-4 flex flex-wrap justify-end gap-2">
      <button
        v-if="(canWrite || canApprove) && isEditing"
        :class="btnOutlineSm('neutral')"
        :disabled="saving"
        data-testid="risky-new"
        @click="startNew"
      >
        <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.plus" /></svg>
        {{ t('payroll.risky_savings.new_entry') }}
      </button>
      <button v-if="canWrite" :class="btnFilled('neutral')" :disabled="saving || !formValid" :title="missingFields.length ? t('payroll.risky_savings.missing_fields', { fields: missingFields.join(', ') }) : undefined" @click="save(false)">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.check" /></svg>
        {{ t('payroll.risky_savings.save_draft') }}
      </button>
      <button v-if="canApprove" data-testid="risky-approve" :class="btnFilled('success')" :disabled="saving || !formValid" :title="missingFields.length ? t('payroll.risky_savings.missing_fields', { fields: missingFields.join(', ') }) : undefined" @click="save(true)">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.badgeCheck" /></svg>
        {{ t('payroll.risky_savings.save_approve') }}
      </button>
    </div>

    <!-- Selhalo načtení: o evidenci nevíme nic, takže jediná akce je opakovat.
         Dřív tu zůstala jen věta a toast, který za pár vteřin zmizel. -->
    <div v-if="failed" class="mt-4 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700" role="alert">
      <p>{{ t('payroll.risky_savings.load_failed') }}</p>
      <button type="button" :class="[btnOutlineSm('danger'), 'mt-2']" data-testid="risky-retry" @click="load">
        <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.cycle" /></svg>
        {{ t('common.empty_state.retry') }}
      </button>
    </div>
    <!-- Prázdná evidence měsíce nebyla dřív vidět NIJAK: panel prostě skončil
         formulářem a nedalo se poznat, jestli je prázdno, nebo se to nenačetlo. -->
    <p
      v-else-if="!loading && items.length === 0"
      class="mt-6 rounded-lg border border-dashed border-neutral-300 px-4 py-6 text-center text-sm text-neutral-500"
      data-testid="risky-empty"
    >
      {{ t('payroll.risky_savings.empty') }}
    </p>
    <div v-else-if="!loading" class="mt-6 overflow-x-auto rounded-lg border border-neutral-200">
      <table class="min-w-full divide-y divide-neutral-200 text-sm">
        <thead><tr class="text-left text-xs uppercase tracking-wide text-neutral-500"><th class="px-4 py-3">{{ t('payroll.risky_savings.employee') }}</th><th class="px-4 py-3">{{ t('payroll.risky_savings.shifts') }}</th><th class="px-4 py-3">{{ t('payroll.risky_savings.contribution') }}</th><th class="px-4 py-3">{{ t('payroll.risky_savings.status_label') }}</th><th class="px-4 py-3 text-right">{{ t('payroll.risky_savings.actions') }}</th></tr></thead>
        <tbody class="divide-y divide-neutral-100">
          <tr v-for="item in items" :key="item.id">
            <td class="px-4 py-3"><p class="font-medium text-neutral-900">{{ item.full_name }}</p><p class="text-xs text-neutral-500">{{ personalNumberLabel(t, item.employment_code) }}</p></td>
            <td class="px-4 py-3">{{ item.qualifying_shift_eighths }} / 8</td>
            <td class="px-4 py-3"><p class="font-medium">{{ item.contribution_minor === null ? '—' : formatMoneyMinor(item.contribution_minor) }}</p><p v-if="item.payment_due_on" class="text-xs text-neutral-500">{{ t('payroll.risky_savings.due_on', { date: formatDate(item.payment_due_on) }) }}</p><p class="text-xs text-neutral-500">{{ item.payment_target_name }} · {{ item.institution_account_masked }}</p></td>
            <td class="px-4 py-3">{{ t(`payroll.risky_savings.status.${item.contribution_status ?? item.status}`) }}</td>
            <td class="px-4 py-3"><div class="flex flex-wrap justify-end gap-2"><button :class="btnOutlineSm('neutral')" @click="edit(item)"><svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.edit" /></svg>{{ t('common.edit') }}</button></div></td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
