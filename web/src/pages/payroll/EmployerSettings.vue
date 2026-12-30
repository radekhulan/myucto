<script setup lang="ts">
import TabIcon from '@/components/ui/TabIcon.vue'
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { isAxiosError } from 'axios'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import {
  payrollApi,
  type PayrollAccountOption,
  type PayrollEmployerAccounts,
  type PayrollEmployerSettings,
  type PayrollEmployerSettingsPayload,
  type PayrollOffice,
  type PayrollOfficeRegistration,
} from '@/api/payroll'
import { useAuthStore } from '@/stores/auth'
import { formatDate } from '@/composables/useFormat'
import { resetPayrollOffices } from '@/composables/usePayrollOffices'
import { useToast } from '@/composables/useToast'
import { apiErrorMessage } from '@/api/errors'
import { btnFilled, btnIconSm, btnOutline, btnOutlineSm, disabledTitle, ICONS } from '@/components/ui/buttonStyles'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import Modal from '@/components/ui/Modal.vue'
import { healthInsurerOptions, isHealthInsurerCode } from '@/utils/healthInsurers'
import HealthInsurerAccounts from './HealthInsurerAccounts.vue'
import AccidentInsuranceRateSettings from './AccidentInsuranceRateSettings.vue'
import EmployerPolicies from './EmployerPolicies.vue'
import PayrollAgreementTemplateSettings from './PayrollAgreementTemplateSettings.vue'
import PayrollDimensions from './PayrollDimensions.vue'
import RegzelProfileSettings from './RegzelProfileSettings.vue'
import JmhzEmployerAnnualEvidenceSettings from './JmhzEmployerAnnualEvidenceSettings.vue'
import PayrollHiddenWarningsPanel from './PayrollHiddenWarningsPanel.vue'
import { codeFromName, OFFICE_CODE_MAX_LENGTH } from '@/utils/slugifyCode'
import {
  INSURANCE_ACCOUNT_FALLBACKS,
  NULLABLE_PAYROLL_ACCOUNT_KEYS,
  insuranceAccountPrefix,
  PAYROLL_ACCOUNT_TYPES,
  normalizedPayrollAccountCode,
  payrollAccount,
  payrollAccountError,
  payrollAccountOptions,
  type PayrollAccountKey,
} from './payrollEmployerAccounts'
import DateInput from '@/components/ui/DateInput.vue'

const { t } = useI18n()
const auth = useAuthStore()
const toast = useToast()
const route = useRoute()
const loading = ref(true)
const saving = ref(false)
const loadFailed = ref(false)
const conflict = ref(false)
const settings = ref<PayrollEmployerSettings | null>(null)
const chartAccounts = ref<PayrollAccountOption[]>([])
type SettingsTab = 'employer' | 'institutions' | 'accounting' | 'policies' | 'agreement_templates' | 'dimensions' | 'submissions' | 'warnings'
const tabIcons = {
  employer: 'user',
  institutions: 'warehouse',
  accounting: 'book',
  policies: 'settings',
  dimensions: 'table',
  submissions: 'paperPlane',
  warnings: 'bell',
  agreement_templates: 'copy',
} as const
const tabs: SettingsTab[] = ['employer', 'institutions', 'accounting', 'policies', 'dimensions', 'submissions', 'warnings', 'agreement_templates']
const postingRequired = computed(() => settings.value?.posting_accounts_required !== false)
const availableTabs = computed(() => tabs.filter(tab => tab !== 'accounting' || postingRequired.value))
/* Skrývat a obnovovat varování smí ten, kdo schvaluje běhy — stejně jako server. */
const canManageWarnings = computed(() => auth.canWrite('payroll.approve'))
// `?tab=` musí platit pro KAŽDOU záložku, ne jen pro `submissions`. Dokud se
// ostatní hodnoty tiše zahazovaly, průvodce prvním nastavením posílal kroky
// „Platební účty institucí", „Předkontace mezd" i „Mzdová politika" na jednu a
// tutéž úvodní záložku a vypadal rozbitě.
const initialTab = String(route.query.tab ?? '')
const activeTab = ref<SettingsTab>(
  (tabs as string[]).includes(initialTab) ? initialTab as SettingsTab : 'employer',
)
watch(() => route.query.tab, value => {
  if (typeof value === 'string' && availableTabs.value.some(tab => tab === value)) activeTab.value = value as SettingsTab
})

type AccountKey = PayrollAccountKey
type FormOffice = PayrollEmployerSettings['offices'][number] & {
  is_new?: boolean
  /** true = uživatel do kódu sáhl ručně, přestaň ho odvozovat z názvu */
  code_manual?: boolean
}
type EmployerSettingsForm = Omit<PayrollEmployerSettingsPayload, 'offices' | 'accounts'> & { accounts: PayrollEmployerAccounts }

const accountRows: Array<{
  key: string
  debit: AccountKey | null
  credit: AccountKey | null
}> = [
  { key: 'employment_gross', debit: 'employment_gross_debit', credit: 'employment_gross_credit' },
  { key: 'partner_gross', debit: 'partner_gross_debit', credit: 'partner_gross_credit' },
  { key: 'statutory_gross', debit: 'statutory_gross_debit', credit: 'statutory_gross_credit' },
  { key: 'statutory_nonpartner_gross', debit: null, credit: 'statutory_nonpartner_gross_credit' },
  { key: 'employer_insurance', debit: 'employer_insurance_debit', credit: null },
  { key: 'social_insurance', debit: null, credit: 'social_insurance_credit' },
  { key: 'health_insurance', debit: null, credit: 'health_insurance_credit' },
  { key: 'income_tax', debit: null, credit: 'income_tax_credit' },
  { key: 'withholding_tax', debit: null, credit: 'withholding_tax_credit' },
  { key: 'other_deductions', debit: null, credit: 'other_deductions_credit' },
  { key: 'enforcement_deductions', debit: null, credit: 'enforcement_deductions_credit' },
  { key: 'enforcement_fee_revenue', debit: null, credit: 'enforcement_fee_revenue_credit' },
  { key: 'partner_settlement', debit: null, credit: 'partner_settlement_credit' },
  { key: 'risky_savings', debit: 'risky_savings_debit', credit: 'risky_savings_credit' },
  { key: 'employee_receivable', debit: 'employee_receivable_debit', credit: null },
  { key: 'non_deductible_benefit', debit: 'non_deductible_benefit_debit', credit: null },
  { key: 'travel_expense', debit: 'travel_expense_debit', credit: null },
  { key: 'accident_insurance', debit: 'accident_insurance_debit', credit: 'accident_insurance_credit' },
]

const insuranceRows = {
  employee: { social: 'employee_social_insurance_credit', health: 'employee_health_insurance_credit' },
  partner: { social: 'partner_social_insurance_credit', health: 'partner_health_insurance_credit' },
  employer_credit: { social: 'employer_social_insurance_credit', health: 'employer_health_insurance_credit' },
  employer_debit: { social: 'employer_social_insurance_debit', health: 'employer_health_insurance_debit' },
} as const
const hasInsuranceDetails = computed(() =>
  Object.values(insuranceRows).some(row => Object.values(row).some(key => settings.value?.accounts[key])),
)

const defaultAccounts: PayrollEmployerAccounts = {
  employment_gross_debit: '521',
  employment_gross_credit: '331',
  partner_gross_debit: '522',
  partner_gross_credit: '366',
  statutory_gross_debit: '523',
  statutory_gross_credit: '366',
  employer_insurance_debit: '524',
  // Syntetika 336, ne analytiky 336.100 / 336.200 z migrace 1618. Tohle je jen
  // hodnota PŘED načtením nastavení firmy; firma, která analytiky v osnově
  // nemá, musí dostat kód, který v ní existuje. Uložené nastavení (ať už se
  // syntetikou, nebo s analytikou) tyhle hodnoty vždycky přepíše.
  social_insurance_credit: '336',
  health_insurance_credit: '336',
  employee_social_insurance_credit: '',
  employee_health_insurance_credit: '',
  partner_social_insurance_credit: '',
  partner_health_insurance_credit: '',
  employer_social_insurance_credit: '',
  employer_health_insurance_credit: '',
  employer_social_insurance_debit: '',
  employer_health_insurance_debit: '',
  // Totéž platí pro 342.100 / 342.200 z migrace 1648 — obě daně se před
  // načtením nastavení ukazují na syntetice, kterou má v osnově každá firma.
  income_tax_credit: '342',
  withholding_tax_credit: '342',
  // Totéž platí pro 379.100 / 379.200 / 379.300 z migrace 1658 — srážky,
  // exekuce i rizikové spoření se před načtením nastavení ukazují na
  // syntetice 379, kterou má v osnově každá firma.
  other_deductions_credit: '379',
  enforcement_deductions_credit: '379',
  // Nepovinná — prázdná, dokud se nenačte nastavení firmy (výchozí 648 dá
  // server jen firmě, která ho v osnově má).
  enforcement_fee_revenue_credit: '',
  // Nepovinná — prázdná = odměna jednatele proti 366 jako dřív; nově zakládané
  // firmě server nabídne 331.
  statutory_nonpartner_gross_credit: '',
  partner_settlement_credit: '365',
  risky_savings_debit: '527',
  risky_savings_credit: '379',
  employee_receivable_debit: '335',
  non_deductible_benefit_debit: '528',
  travel_expense_debit: '512',
  accident_insurance_debit: '548',
  accident_insurance_credit: '379',
}

const form = reactive<EmployerSettingsForm>({
  row_version: 0,
  default_office_code: '',
  employer_registration_number: null,
  social_security_office_code: null,
  default_health_insurer_code: null,
  payroll_contact_name: null,
  payroll_contact_email: null,
  payroll_contact_phone: null,
  wage_rounding: 'ceil',
  meal_minimum_work_minutes: null,
  posting_granularity: 'summary',
  accounts: { ...defaultAccounts },
})
const formOffices = ref<FormOffice[]>([])
const registrationOffice = ref<PayrollOffice | null>(null)
const registrationHistory = ref<PayrollOfficeRegistration[]>([])
const registrationSaving = ref(false)
const registrationForm = reactive({
  effective_from: new Date().toISOString().slice(0, 10),
  social_security_variable_symbol: '',
  source_reference: '',
})
/*
 * Kontrolní číslici a kód okresu VS ČSSZ ověřuje server stejným pravidlem jako
 * příprava podání; chyba se ukazuje u pole, ne jen v toastu.
 */
const registrationVsServerError = ref<string | null>(null)
const testVsServerErrors = ref<Record<string, string>>({})

type CsszVariableSymbolError = { office_code?: string, reason?: string }

function csszVariableSymbolError(error: unknown): CsszVariableSymbolError | null {
  if (!isAxiosError<{ error?: { code?: string } & CsszVariableSymbolError }>(error)) return null
  const body = error.response?.data?.error
  return body?.code === 'payroll_office_variable_symbol_invalid' ? body : null
}

function csszVariableSymbolMessage(details: CsszVariableSymbolError): string {
  return t('payroll.employer.validation.cssz_variable_symbol_invalid', { reason: details.reason ?? '' })
}

function testVsServerError(office: FormOffice): string | null {
  return testVsServerErrors.value[office.code.trim().toUpperCase()] ?? null
}

function clearTestVsServerError(office: FormOffice): void {
  const code = office.code.trim().toUpperCase()
  if (code in testVsServerErrors.value) {
    const { [code]: _removed, ...rest } = testVsServerErrors.value
    testVsServerErrors.value = rest
  }
}

const canWrite = computed(() => auth.canWrite('payroll.settings'))
const canWriteAgreementTemplates = computed(() => auth.canWrite('payroll.employment.write'))
const canWriteSubmissions = computed(() => auth.canWrite('payroll.submissions'))
const activeOffices = computed(() => formOffices.value.filter(office => office.is_active))
const officeOptions = computed(() => activeOffices.value
  .map(office => ({
    value: office.code.trim().toUpperCase(),
    label: `${office.code.trim().toUpperCase()} - ${office.name || t('payroll.employer.unnamed_office')}`,
  }))
  .filter(option => option.value !== ''))
const officeCodes = computed(() => formOffices.value.map(office => office.code.trim().toUpperCase()))
const duplicateOfficeCodes = computed(() => new Set(
  officeCodes.value.filter((code, index, all) => code !== '' && all.indexOf(code) !== index),
))
const hasInvalidOffice = computed(() => formOffices.value.some((_office, index) =>
  officeCodeError(index) !== null
  || officeNameError(index) !== null,
))
const defaultOfficeValid = computed(() =>
  activeOffices.value.some(office => office.code.trim().toUpperCase() === form.default_office_code),
)
const insurerOptions = healthInsurerOptions()
const healthInsurerValid = computed(() => {
  const code = form.default_health_insurer_code?.trim() ?? ''
  return code === '' || isHealthInsurerCode(code)
})
/**
 * Kód OSSZ je trojmístný (JMHZ 1.4.1.6, atribut 10004 „Pracoviště ČSSZ" míří na
 * číselník okresů — všech 89 položek má právě tři číslice). Do teď to bylo pole
 * `maxlength=16` bez tvaru, takže do zákonných podání i do platebních příkazů
 * mohl projít jakýkoli řetězec. Prázdné pole zůstává v pořádku, kód je nepovinný.
 */
const socialSecurityOfficeCodeValid = computed(() => {
  const code = form.social_security_office_code?.trim() ?? ''
  return code === '' || /^\d{3}$/.test(code)
})
const emailValid = computed(() => {
  const email = form.payroll_contact_email?.trim() ?? ''
  return email === '' || /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)
})
const accountsValid = computed(() =>
  !postingRequired.value || (Object.keys(form.accounts) as AccountKey[])
    .every(key => payrollAccountError(chartAccounts.value, key, form.accounts[key]) === null),
)
const officesValid = computed(() =>
  formOffices.value.length > 0
  && activeOffices.value.length > 0
  && !hasInvalidOffice.value
  && duplicateOfficeCodes.value.size === 0
  && defaultOfficeValid.value,
)
const companyMealMinutesValid = computed(() => {
  const minimum = form.meal_minimum_work_minutes
  return minimum == null || (Number.isInteger(minimum) && minimum >= 180 && minimum <= 1440)
})
const isValid = computed(() =>
  emailValid.value
  && healthInsurerValid.value
  && socialSecurityOfficeCodeValid.value
  && accountsValid.value
  && officesValid.value
  && companyMealMinutesValid.value)
const showValidation = ref(false)

function nullable(value: string | null): string | null {
  const normalized = value?.trim() ?? ''
  return normalized === '' ? null : normalized
}

function normalizedAccounts(): PayrollEmployerAccounts {
  const accounts = { ...form.accounts }
  for (const key of Object.keys(accounts) as AccountKey[]) {
    accounts[key] = normalizedPayrollAccountCode(accounts[key])
  }
  return accounts
}

function fillForm(value: PayrollEmployerSettings) {
  form.row_version = value.row_version
  form.default_office_code = value.default_office_code ?? ''
  form.employer_registration_number = value.employer_registration_number
  form.social_security_office_code = value.social_security_office_code
  form.default_health_insurer_code = value.default_health_insurer_code
  form.payroll_contact_name = value.payroll_contact_name
  form.payroll_contact_email = value.payroll_contact_email
  form.payroll_contact_phone = value.payroll_contact_phone
  form.wage_rounding = value.wage_rounding ?? 'ceil'
  form.meal_minimum_work_minutes = value.meal_minimum_work_minutes ?? null
  form.posting_granularity = value.posting_granularity ?? 'summary'
  // Sloučení, ne náhrada: server, který novou předkontaci ještě nezná (starší
  // API proti novějšímu klientovi, nedoběhlá migrace), by jinak nechal klíč
  // `undefined` a stránka by spadla na prvním našeptávači účtu.
  form.accounts = { ...defaultAccounts, ...value.accounts }
  formOffices.value = value.offices.map(office => ({ ...office, code_manual: true }))
  showValidation.value = false
}

async function load() {
  loading.value = true
  loadFailed.value = false
  try {
    const value = await payrollApi.employerSettings()
    chartAccounts.value = value.posting_accounts_required === false ? [] : await payrollApi.accountOptions()
    settings.value = value
    fillForm(value)
    if (!postingRequired.value && activeTab.value === 'accounting') activeTab.value = 'employer'
    conflict.value = false
  } catch {
    loadFailed.value = true
    toast.error(t('payroll.employer.load_failed'))
  } finally {
    loading.value = false
  }
}

async function save() {
  showValidation.value = true
  if (!canWrite.value || !isValid.value) return
  saving.value = true
  conflict.value = false
  try {
    const value = await payrollApi.saveEmployerSettings({
      row_version: form.row_version,
      default_office_code: form.default_office_code,
      employer_registration_number: nullable(form.employer_registration_number),
      social_security_office_code: nullable(form.social_security_office_code),
      default_health_insurer_code: nullable(form.default_health_insurer_code),
      payroll_contact_name: nullable(form.payroll_contact_name),
      payroll_contact_email: nullable(form.payroll_contact_email),
      payroll_contact_phone: nullable(form.payroll_contact_phone),
      wage_rounding: form.wage_rounding,
      meal_minimum_work_minutes: form.meal_minimum_work_minutes,
      ...(postingRequired.value ? { posting_granularity: form.posting_granularity, accounts: normalizedAccounts() } : {}),
      offices: formOffices.value.map(office => ({
        code: office.code.trim().toUpperCase(),
        name: office.name.trim(),
        // VS has append-only effective history; the bulk profile may never
        // overwrite the legacy live projection.
        social_security_variable_symbol: null,
        // Testovací VS na rozdíl od ostrého žádnou účinnou historii nemá —
        // je to pevný technický identifikátor sandboxu ČSSZ, ukládá se přímo.
        test_social_security_variable_symbol: nullable(office.test_social_security_variable_symbol),
        is_active: office.is_active,
      })),
    })
    settings.value = value
    fillForm(value)
    testVsServerErrors.value = {}
    resetPayrollOffices()
    toast.success(t('payroll.employer.saved'))
  } catch (error: unknown) {
    const vsError = csszVariableSymbolError(error)
    if (isAxiosError(error) && error.response?.status === 409) {
      conflict.value = true
    } else if (vsError?.office_code) {
      testVsServerErrors.value = {
        ...testVsServerErrors.value,
        [vsError.office_code]: csszVariableSymbolMessage(vsError),
      }
      toast.error(t('payroll.employer.save_failed'))
    } else {
      const message = isAxiosError<{ error?: { message?: string } }>(error)
        ? error.response?.data?.error?.message
        : null
      toast.error(message || t('payroll.employer.save_failed'))
    }
  } finally {
    saving.value = false
  }
}

/**
 * Odkdy firma vede mzdy. Slouží jako výchozí účinnost registrace u ČSSZ —
 * variabilní symbol platí od té doby, ne ode dneška.
 */
const payrollStartDate = ref<string | null>(null)
const newestRegistrationIndex = computed(() => {
  if (registrationHistory.value.length === 0) return -1
  let newest = 0
  registrationHistory.value.forEach((version, index) => {
    if (version.effective_from > registrationHistory.value[newest].effective_from) newest = index
  })

  return newest
})

async function undoRegistration(version: PayrollOfficeRegistration): Promise<void> {
  if (registrationOffice.value === null || registrationSaving.value) return
  registrationSaving.value = true
  try {
    await payrollApi.deleteOfficeRegistration(registrationOffice.value.id, version.id)
    registrationHistory.value = await payrollApi.officeRegistrations(registrationOffice.value.id)
    toast.success(t('payroll.employer.registration_undone'))
  } catch (error) {
    toast.error(apiErrorMessage(error, t('payroll.employer.registration_undo_failed')))
  } finally {
    registrationSaving.value = false
  }
}

async function openRegistration(office: PayrollOffice) {
  registrationOffice.value = office
  /*
   * Výchozí datum NENÍ dnešek. Variabilní symbol přiděluje ČSSZ při registraci
   * zaměstnavatele, ne v den, kdy ho účetní opíše do aplikace. Dnešek jako
   * výchozí hodnota proto zneplatnil registraci pro všechny předchozí měsíce
   * a mzdy za ně pak nešlo spustit — a protože nová verze musí navazovat až
   * za poslední uloženou, nedalo se to ani opravit.
   *
   * Bere se tedy datum, odkdy firma vede mzdy v aplikaci; na dnešek se to
   * vrátí jen tehdy, když ho neznáme.
   */
  registrationForm.effective_from = payrollStartDate.value
    ?? new Date().toISOString().slice(0, 10)
  registrationForm.social_security_variable_symbol = ''
  registrationForm.source_reference = ''
  registrationVsServerError.value = null
  try {
    registrationHistory.value = await payrollApi.officeRegistrations(office.id)
  } catch {
    registrationHistory.value = []
    toast.error(t('payroll.employer.registration_history_failed'))
  }
}

function closeRegistration() {
  registrationOffice.value = null
}

/**
 * Uložit jde s desetimístným VS. Ten je povinný, protože ho ČSSZ přiděluje jako
 * identifikátor plátce pojistného a jde na každý platební příkaz i do podání —
 * bez něj by registrace nebyla k ničemu.
 *
 * Zdroj (odkaz na výměr) povinný NENÍ. Byla to naše poznámka do evidence, ne
 * cizí požadavek, a přesto kvůli ní nešlo uložit VS opsaný z papíru na stole.
 */
const registrationVsValid = computed(() =>
  /^\d{10}$/.test(registrationForm.social_security_variable_symbol))

async function saveRegistration() {
  if (!registrationOffice.value || !registrationVsValid.value) return
  registrationSaving.value = true
  registrationVsServerError.value = null
  try {
    const saved = await payrollApi.createOfficeRegistration(registrationOffice.value.id, {
      effective_from: registrationForm.effective_from,
      social_security_variable_symbol: registrationForm.social_security_variable_symbol,
      source_reference: registrationForm.source_reference.trim(),
    })
    registrationHistory.value = [saved, ...registrationHistory.value]
    toast.success(t('payroll.employer.registration_saved_detail', {
      symbol: saved.social_security_variable_symbol,
      date: formatDate(saved.effective_from),
    }))
    // Uloženo: dialog se zavře sám. Dřív zůstal otevřený s prázdným formulářem
    // a nebylo poznat, jestli se registrace zapsala.
    closeRegistration()
  } catch (error: unknown) {
    const vsError = csszVariableSymbolError(error)
    if (vsError !== null) {
      registrationVsServerError.value = csszVariableSymbolMessage(vsError)
      return
    }
    const message = isAxiosError<{ error?: { message?: string } }>(error)
      ? error.response?.data?.error?.message : null
    toast.error(message || t('payroll.employer.registration_save_failed'))
  } finally {
    registrationSaving.value = false
  }
}

function addOffice() {
  formOffices.value.push({
    id: 0,
    code: '',
    name: '',
    social_security_variable_symbol: null,
    test_social_security_variable_symbol: null,
    is_active: true,
    row_version: 0,
    is_new: true,
    code_manual: false,
  })
}

/**
 * Uživatel píše NÁZEV účtárny → kód se z něj odvodí sám (verzálkový slug),
 * dokud do něj ručně nesáhl. Kolize s existující účtárnou řeší suffix `_2`,
 * aby to nespadlo až na serverové unikátní validaci.
 */
function onOfficeNameInput(index: number) {
  const office = formOffices.value[index]
  if (!office?.is_new || office.code_manual) return
  const taken = formOffices.value
    .filter((_row, position) => position !== index)
    .map(row => row.code)
  const wasDefault = office.code !== '' && form.default_office_code === office.code
  office.code = codeFromName(office.name, taken, OFFICE_CODE_MAX_LENGTH)
  if (office.is_active && (wasDefault || !defaultOfficeValid.value)) {
    form.default_office_code = office.code
  }
}

/** Ruční zásah do kódu vypne odvozování; smazání kódu ho zase zapne. */
function onOfficeCodeInput(index: number) {
  const office = formOffices.value[index]
  if (!office) return
  office.code_manual = office.code.trim() !== ''
}

function removeNewOffice(index: number) {
  const removed = formOffices.value[index]
  if (!removed?.is_new) return
  const removedCode = removed.code.trim().toUpperCase()
  formOffices.value.splice(index, 1)
  if (form.default_office_code === removedCode) {
    form.default_office_code = activeOffices.value[0]?.code.trim().toUpperCase() ?? ''
  }
}

function normalizeOfficeCode(index: number) {
  const office = formOffices.value[index]
  if (!office) return
  office.code = office.code.trim().toUpperCase()
  if (!defaultOfficeValid.value && office.is_active && office.code !== '') {
    form.default_office_code = office.code
  }
}

function updateOfficeActivity(index: number) {
  const office = formOffices.value[index]
  if (!office) return
  const code = office.code.trim().toUpperCase()
  if (office.is_active && form.default_office_code === '' && code !== '') {
    form.default_office_code = code
  } else if (!office.is_active && form.default_office_code === code) {
    form.default_office_code = activeOffices.value
      .find(candidate => candidate.code.trim().toUpperCase() !== code)
      ?.code.trim().toUpperCase() ?? ''
  }
}

function officeCodeError(index: number): string | null {
  const code = formOffices.value[index]?.code.trim().toUpperCase() ?? ''
  if (!/^[A-Z0-9][A-Z0-9_-]{0,31}$/.test(code)) return t('payroll.employer.validation.office_code')
  if (duplicateOfficeCodes.value.has(code)) return t('payroll.employer.validation.office_code_duplicate')
  return null
}

function officeNameError(index: number): string | null {
  const name = formOffices.value[index]?.name.trim() ?? ''
  return name === '' || name.length > 190 ? t('payroll.employer.validation.office_name') : null
}

function accountLabel(key: string): string {
  return t(`payroll.employer.accounting.${key}`)
}

/**
 * Věta pod názvem předkontace. Popisek sám o sobě říká, ČEHO se účet týká, ale
 * ne PROČ tam ta částka patří — a u předkontací, které přibyly později
 * (spoření u rizikové práce, pohledávka za zaměstnancem, nedaňová část
 * benefitu, cestovné) je právě to jediné, podle čeho se dá poznat, že je účet
 * nastavený správně. Kde věta není, se nic nevykreslí.
 */
const ACCOUNT_ROW_HINTS: ReadonlySet<string> = new Set([
  'risky_savings',
  'employee_receivable',
  'non_deductible_benefit',
  'travel_expense',
  'withholding_tax',
  'enforcement_deductions',
  'enforcement_fee_revenue',
  'accident_insurance',
])

/** Řádky, jejichž jediná předkontace smí zůstat nenastavená — bez hvězdičky. */
function accountRowRequired(row: { debit: AccountKey | null, credit: AccountKey | null }): boolean {
  return [row.debit, row.credit]
    .some(key => key !== null && !NULLABLE_PAYROLL_ACCOUNT_KEYS.has(key))
}

function accountRowHint(key: string): string {
  return ACCOUNT_ROW_HINTS.has(key) ? t(`payroll.employer.accounting_row_hint.${key}`) : ''
}

function accountAriaLabel(rowKey: string, side: 'debit' | 'credit'): string {
  return t('payroll.employer.account_aria_label', {
    item: accountLabel(rowKey),
    side: t(`payroll.employer.${side}`),
  })
}

function accountValid(key: AccountKey): boolean {
  return payrollAccountError(chartAccounts.value, key, form.accounts[key]) === null
}

function accountOptions(key: AccountKey) {
  return payrollAccountOptions(chartAccounts.value, key)
}

function selectedAccountOption(key: AccountKey) {
  const code = normalizedPayrollAccountCode(form.accounts[key])
  if (code === '') return null
  const account = payrollAccount(chartAccounts.value, code)
  return {
    value: code,
    label: code,
    secondary: account?.name,
  }
}

function setAccount(key: AccountKey, code: string | number | null) {
  form.accounts[key] = code === null ? '' : normalizedPayrollAccountCode(String(code))
}

function accountHelp(key: AccountKey): string {
  const error = payrollAccountError(chartAccounts.value, key, form.accounts[key])
  if (error === 'wrong_type') {
    return t('payroll.employer.validation.account_wrong_type', {
      type: t(`payroll.employer.account_type.${PAYROLL_ACCOUNT_TYPES[key]}`),
    })
  }
  if (error === 'wrong_prefix') {
    return t('payroll.employer.validation.account_wrong_prefix', { code: insuranceAccountPrefix(key) })
  }
  if (error !== null) return t(`payroll.employer.validation.account_${error}`)
  if (NULLABLE_PAYROLL_ACCOUNT_KEYS.has(key) && normalizedPayrollAccountCode(form.accounts[key]) === '') {
    const fallback = INSURANCE_ACCOUNT_FALLBACKS[key]
    if (fallback) return t('payroll.employer.insurance_inherited', { code: form.accounts[fallback] })
    return t('payroll.employer.account_not_set')
  }
  return payrollAccount(chartAccounts.value, form.accounts[key])?.name ?? ''
}

onMounted(async () => {
  await load()
  /*
   * Datum, odkdy firma vede mzdy. Slouží jako výchozí účinnost registrace
   * u ČSSZ; když ho neznáme, zůstane null a dialog spadne na dnešek.
   * Selhání se schválně mlčí — je to pohodlí, ne podmínka.
   */
  try {
    const period = (await payrollApi.activation()).state.start_period
    payrollStartDate.value = period === null
      ? null
      : (period.length === 7 ? `${period}-01` : period)
  } catch {
    payrollStartDate.value = null
  }
  // Skok na kotvu až po načtení: sekce se vykreslí teprve s daty, takže hned
  // po připojení komponenty by cíl v DOM ještě nebyl a odkaz z průvodce by
  // skončil na začátku stránky.
  await nextTick()
  const target = route.hash.slice(1)
  if (target !== '') {
    document.getElementById(target)?.scrollIntoView({ block: 'start' })
  }
})
</script>

<template>
  <div class="space-y-6">
    <header class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold text-neutral-900">{{ t('payroll.employer.title') }}</h1>
        <p class="mt-1 max-w-3xl text-sm text-neutral-500">{{ t('payroll.employer.subtitle') }}</p>
      </div>
      <button
        v-if="settings && canWrite && (activeTab === 'employer' || activeTab === 'accounting')"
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
    </header>

    <nav
      class="flex flex-wrap gap-1 border-b border-neutral-200"
      role="tablist"
      :aria-label="t('payroll.employer.tabs.label')"
    >
      <button
        v-for="tab in availableTabs"
        :key="tab"
        type="button"
        role="tab"
        :aria-selected="activeTab === tab"
        class="-mb-px inline-flex items-center gap-1.5 cursor-pointer whitespace-nowrap border-b-2 px-4 py-2 text-sm font-medium transition-colors"
        :class="activeTab === tab
          ? 'border-payroll-600 text-payroll-600'
          : 'border-transparent text-neutral-600 hover:border-neutral-300 hover:text-neutral-900'"
        @click="activeTab = tab"
      >
        <TabIcon :name="tabIcons[tab]" />
        {{ t(`payroll.employer.tabs.${tab}`) }}
      </button>
    </nav>

    <div v-if="loading" class="space-y-4">
      <div class="h-32 animate-pulse rounded-xl bg-neutral-100" />
      <div class="h-72 animate-pulse rounded-xl bg-neutral-100" />
    </div>

    <section v-else-if="loadFailed" class="rounded-xl border border-danger-500/30 bg-danger-50 p-5 sm:p-6">
      <h2 class="font-semibold text-neutral-900">{{ t('payroll.employer.error_title') }}</h2>
      <p class="mt-1 text-sm text-neutral-600">{{ t('payroll.employer.load_failed') }}</p>
      <div class="mt-4 flex flex-wrap gap-2">
        <button type="button" :class="btnOutline('danger')" @click="load">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.cycle" />
          </svg>
          {{ t('payroll.employer.retry') }}
        </button>
      </div>
    </section>

    <template v-else-if="settings">
      <section
        v-if="conflict && (activeTab === 'employer' || activeTab === 'accounting')"
        class="rounded-xl border border-warning-500/40 bg-warning-50 p-4 sm:p-5"
      >
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 class="font-semibold text-neutral-900">{{ t('payroll.employer.conflict_title') }}</h2>
            <p class="mt-1 text-sm text-neutral-600">{{ t('payroll.employer.conflict_description') }}</p>
          </div>
          <button type="button" :class="btnOutline('warning')" :disabled="loading" @click="load">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.cycle" />
            </svg>
            {{ t('payroll.employer.reload') }}
          </button>
        </div>
      </section>

      <section
        v-if="showValidation && !isValid && (activeTab === 'employer' || activeTab === 'accounting')"
        class="rounded-xl border border-danger-500/30 bg-danger-50 p-4 text-sm text-danger-700"
        role="alert"
      >
        <p class="font-medium">{{ t('payroll.employer.validation.title') }}</p>
        <ul class="mt-2 list-disc space-y-1 pl-5">
          <li v-if="!officesValid">{{ t('payroll.employer.validation.offices') }}</li>
          <li v-if="!socialSecurityOfficeCodeValid">{{ t('payroll.employer.validation.social_security_office_code') }}</li>
          <!-- Bez téhle položky uměl souhrn vyskočit s prázdným seznamem: `isValid`
               na pojišťovnu kouká, výčet důvodů ji ale nezmiňoval. -->
          <li v-if="!healthInsurerValid">{{ t('payroll.employer.validation.default_health_insurer_code') }}</li>
          <li v-if="!emailValid">{{ t('payroll.employer.validation.email') }}</li>
          <li v-if="!accountsValid">{{ t('payroll.employer.validation.accounts') }}</li>
        </ul>
      </section>

      <section
        v-if="activeTab === 'employer'"
        id="payroll-employer-registration"
        class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6"
      >
        <div class="mb-5">
          <h2 class="text-lg font-semibold text-neutral-900">{{ t('payroll.employer.registration_title') }}</h2>
          <p class="mt-1 text-sm text-neutral-500">{{ t('payroll.employer.registration_hint') }}</p>
        </div>

        <div class="grid grid-cols-1 gap-5 md:grid-cols-2 xl:grid-cols-3">
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.registration_number') }}</span>
            <input v-model="form.employer_registration_number" type="text" maxlength="32" autocomplete="off" :disabled="!canWrite" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-50 disabled:text-neutral-500">
            <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.employer.registration_number_hint') }}</span>
          </label>

          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.social_security_office_code') }}</span>
            <input
              v-model="form.social_security_office_code"
              data-test="social-security-office-code"
              type="text"
              inputmode="numeric"
              maxlength="3"
              autocomplete="off"
              :disabled="!canWrite"
              :aria-invalid="showValidation && !socialSecurityOfficeCodeValid"
              class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 font-mono text-sm text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-50 disabled:text-neutral-500"
            >
            <span v-if="showValidation && !socialSecurityOfficeCodeValid" class="mt-1 block text-xs text-danger-600">{{ t('payroll.employer.validation.social_security_office_code') }}</span>
            <span v-else class="mt-1 block text-xs text-neutral-500">{{ t('payroll.employer.social_security_office_code_hint') }}</span>
          </label>

          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.default_health_insurer_code') }}</span>
            <SearchableSelect
              :model-value="form.default_health_insurer_code || null"
              :options="insurerOptions"
              :placeholder="t('payroll.employer.select_default_health_insurer')"
              :no-results-label="t('payroll.employer.account_no_results')"
              :disabled="!canWrite"
              :invalid="showValidation && !healthInsurerValid"
              accent="payroll"
              data-test="default-health-insurer"
              @update:model-value="form.default_health_insurer_code = $event"
            />
            <span v-if="showValidation && !healthInsurerValid" class="mt-1 block text-xs text-danger-600">{{ t('payroll.employer.validation.default_health_insurer_code') }}</span>
          </label>

          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.default_office') }}<RequiredMark /></span>
            <SearchableSelect
              :model-value="form.default_office_code || null"
              :options="officeOptions"
              :placeholder="t('payroll.employer.select_default_office')"
              :no-results-label="t('payroll.employer.account_no_results')"
              :clearable="false"
              :disabled="!canWrite || activeOffices.length === 0"
              accent="payroll"
              @update:model-value="form.default_office_code = $event ?? ''"
            />
            <span v-if="showValidation && !defaultOfficeValid" class="mt-1 block text-xs text-danger-600">{{ t('payroll.employer.validation.default_office') }}</span>
          </label>
        </div>
      </section>

      <section
        v-if="activeTab === 'employer'"
        class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6"
      >
        <div class="mb-5">
          <h2 class="text-lg font-semibold text-neutral-900">{{ t('payroll.employer.contact_title') }}</h2>
          <p class="mt-1 text-sm text-neutral-500">{{ t('payroll.employer.contact_hint') }}</p>
        </div>
        <div class="grid grid-cols-1 gap-5 md:grid-cols-2 xl:grid-cols-3">
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.contact_name') }}</span>
            <input v-model="form.payroll_contact_name" type="text" maxlength="190" autocomplete="name" :disabled="!canWrite" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-50 disabled:text-neutral-500">
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.contact_email') }}</span>
            <input v-model="form.payroll_contact_email" type="email" maxlength="190" autocomplete="email" :disabled="!canWrite" :aria-invalid="!emailValid" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-50 disabled:text-neutral-500">
            <span v-if="showValidation && !emailValid" class="mt-1 block text-xs text-danger-600">{{ t('payroll.employer.validation.email') }}</span>
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.contact_phone') }}</span>
            <input v-model="form.payroll_contact_phone" type="tel" maxlength="40" autocomplete="tel" :disabled="!canWrite" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-50 disabled:text-neutral-500">
          </label>
        </div>
      </section>

      <section
        v-if="activeTab === 'employer'"
        class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6"
      >
        <div class="mb-5">
          <h2 class="text-lg font-semibold text-neutral-900">{{ t('payroll.employer.rounding_title') }}</h2>
          <p class="mt-1 text-sm text-neutral-500">{{ t('payroll.employer.rounding_hint') }}</p>
        </div>
        <label class="block max-w-xl">
          <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.rounding_label') }}</span>
          <select v-model="form.wage_rounding" data-testid="wage-rounding" :disabled="!canWrite" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-50 disabled:text-neutral-500">
            <option value="ceil">{{ t('payroll.employer.rounding_ceil') }}</option>
            <option value="half_up">{{ t('payroll.employer.rounding_half_up') }}</option>
          </select>
        </label>
      </section>

      <section v-if="activeTab === 'employer'" class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6">
        <h2 class="mb-2 text-lg font-semibold text-neutral-900">{{ t('payroll.employer.meal_title') }}</h2>
        <label class="block max-w-xl">
          <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.meal_minimum_label') }}</span>
          <input
            :value="form.meal_minimum_work_minutes ?? ''"
            type="number" min="180" max="1440" step="1" :disabled="!canWrite"
            data-testid="meal-minimum-work-minutes"
            :aria-invalid="!companyMealMinutesValid"
            class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-50 disabled:text-neutral-500"
            @input="form.meal_minimum_work_minutes = ($event.target as HTMLInputElement).value === '' ? null : ($event.target as HTMLInputElement).valueAsNumber"
          >
          <span class="mt-1 block text-sm text-neutral-500">{{ t('payroll.employer.meal_minimum_hint') }}</span>
          <span v-if="!companyMealMinutesValid" class="mt-1 block text-sm text-danger-700">{{ t('payroll.employer.meal_minimum_invalid') }}</span>
        </label>
      </section>

      <section
        v-if="activeTab === 'employer'"
        id="payroll-employer-offices"
        class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6"
      >
        <div class="mb-5 flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 class="text-lg font-semibold text-neutral-900">{{ t('payroll.employer.offices_title') }}</h2>
            <p class="mt-1 max-w-3xl text-sm text-neutral-500">{{ t('payroll.employer.offices_hint') }}</p>
          </div>
          <button v-if="canWrite" type="button" :class="btnFilled('primary')" @click="addOffice">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.plus" />
            </svg>
            {{ t('payroll.employer.add_office') }}
          </button>
        </div>

        <div v-if="formOffices.length === 0" class="rounded-lg border border-dashed border-neutral-300 px-4 py-8 text-center">
          <p class="text-sm text-neutral-500">{{ t('payroll.employer.offices_empty') }}</p>
          <button v-if="canWrite" type="button" :class="`${btnFilled('primary')} mt-4`" @click="addOffice">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
            {{ t('payroll.employer.add_first_office') }}
          </button>
        </div>

        <div v-else class="hidden overflow-x-auto md:block">
          <table class="min-w-[1040px] divide-y divide-neutral-200 text-sm">
            <thead>
              <tr class="text-left text-xs uppercase tracking-wide text-neutral-500">
                <th class="px-3 py-2">{{ t('payroll.employer.office_name') }}<RequiredMark /></th>
                <th class="px-3 py-2">{{ t('payroll.employer.office_code') }}<RequiredMark /></th>
                <th class="px-3 py-2">{{ t('payroll.employer.office_social_security_variable_symbol') }}</th>
                <th class="px-3 py-2">{{ t('payroll.employer.office_test_social_security_variable_symbol') }}</th>
                <th class="px-3 py-2">{{ t('payroll.employer.office_status') }}</th>
                <th class="w-10 px-3 py-2"><span class="sr-only">{{ t('common.actions') }}</span></th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="(office, index) in formOffices" :key="office.id || `new-${index}`">
                <td class="px-3 py-3 align-top">
                  <input v-model="office.name" data-office-name type="text" maxlength="190" :disabled="!canWrite" :aria-invalid="showValidation && officeNameError(index) !== null" class="h-9 min-w-64 rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-50 disabled:text-neutral-500" @input="onOfficeNameInput(index)">
                  <span v-if="showValidation && officeNameError(index)" class="mt-1 block text-xs text-danger-600">{{ officeNameError(index) }}</span>
                </td>
                <td class="px-3 py-3 align-top">
                  <input v-model="office.code" data-office-code type="text" maxlength="32" :disabled="!canWrite || !office.is_new" :aria-invalid="showValidation && officeCodeError(index) !== null" class="h-9 w-36 rounded-md border border-neutral-300 bg-surface px-3 font-mono text-sm uppercase text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-50 disabled:text-neutral-500" @input="onOfficeCodeInput(index)" @blur="normalizeOfficeCode(index)">
                  <span v-if="showValidation && officeCodeError(index)" class="mt-1 block max-w-48 text-xs text-danger-600">{{ officeCodeError(index) }}</span>
                  <span v-else-if="office.is_new" class="mt-1 block max-w-48 text-xs text-neutral-500">{{ t('payroll.employer.office_code_hint') }}</span>
                </td>
                <td class="px-3 py-3 align-top">
                  <button
                    v-if="office.id > 0"
                    type="button"
                    :class="[btnOutline('success'), 'whitespace-nowrap']"
                    :disabled="!canWrite"
                    @click="openRegistration(office)"
                  >
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
                    {{ t('payroll.employer.manage_registration') }}
                  </button>
                  <span v-else class="text-xs text-neutral-500">{{ t('payroll.employer.registration_after_office_save') }}</span>
                </td>
                <td class="px-3 py-3 align-top">
                  <input v-model="office.test_social_security_variable_symbol" data-office-test-vs type="text" inputmode="numeric" maxlength="10" :disabled="!canWrite" :aria-invalid="testVsServerError(office) !== null" class="h-9 w-36 rounded-md border border-neutral-300 bg-surface px-3 font-mono text-sm text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-50 disabled:text-neutral-500" @input="clearTestVsServerError(office)">
                  <span v-if="testVsServerError(office)" class="mt-1 block max-w-40 text-xs text-danger-600" data-office-test-vs-error>{{ testVsServerError(office) }}</span>
                  <span v-else class="mt-1 block max-w-40 text-xs text-neutral-500">{{ t('payroll.employer.office_test_social_security_variable_symbol_hint') }}</span>
                </td>
                <td class="px-3 py-3 align-top">
                  <label class="inline-flex min-h-9 cursor-pointer items-center gap-2">
                    <input v-model="office.is_active" type="checkbox" :disabled="!canWrite" class="h-4 w-4 rounded border-neutral-300 text-payroll-600 focus:ring-payroll-500" @change="updateOfficeActivity(index)">
                    <span :class="office.is_active ? 'text-success-700' : 'text-neutral-500'">{{ office.is_active ? t('payroll.employer.active') : t('payroll.employer.inactive') }}</span>
                  </label>
                </td>
                <td class="px-3 py-3 align-top">
                  <button v-if="canWrite && office.is_new" type="button" :class="btnIconSm('danger')" :title="t('payroll.employer.remove_office')" :aria-label="t('payroll.employer.remove_office')" @click="removeNewOffice(index)">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-if="formOffices.length > 0" class="grid grid-cols-1 gap-3 md:hidden">
          <article v-for="(office, index) in formOffices" :key="office.id || `mobile-new-${index}`" class="rounded-lg border border-neutral-200 p-4">
            <div class="flex items-start justify-between gap-3">
              <span :class="['inline-flex rounded-full px-2 py-0.5 text-xs font-medium', office.is_active ? 'bg-success-50 text-success-700' : 'bg-neutral-100 text-neutral-600']">
                {{ office.is_active ? t('payroll.employer.active') : t('payroll.employer.inactive') }}
              </span>
              <button v-if="canWrite && office.is_new" type="button" :class="btnIconSm('danger')" :title="t('payroll.employer.remove_office')" :aria-label="t('payroll.employer.remove_office')" @click="removeNewOffice(index)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
              </button>
            </div>
            <div class="mt-3 grid grid-cols-1 gap-3">
              <label class="block">
                <span class="mb-1 block text-xs text-neutral-500">{{ t('payroll.employer.office_name') }}<RequiredMark /></span>
                <input v-model="office.name" type="text" maxlength="190" :disabled="!canWrite" :aria-invalid="showValidation && officeNameError(index) !== null" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-50 disabled:text-neutral-500" @input="onOfficeNameInput(index)">
                <span v-if="showValidation && officeNameError(index)" class="mt-1 block text-xs text-danger-600">{{ officeNameError(index) }}</span>
              </label>
              <label class="block">
                <span class="mb-1 block text-xs text-neutral-500">{{ t('payroll.employer.office_code') }}<RequiredMark /></span>
                <input v-model="office.code" type="text" maxlength="32" :disabled="!canWrite || !office.is_new" :aria-invalid="showValidation && officeCodeError(index) !== null" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 font-mono text-sm uppercase text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-50 disabled:text-neutral-500" @input="onOfficeCodeInput(index)" @blur="normalizeOfficeCode(index)">
                <span v-if="showValidation && officeCodeError(index)" class="mt-1 block text-xs text-danger-600">{{ officeCodeError(index) }}</span>
                <span v-else-if="office.is_new" class="mt-1 block text-xs text-neutral-500">{{ t('payroll.employer.office_code_hint') }}</span>
              </label>
              <label class="block">
                <span class="mb-1 block text-xs text-neutral-500">{{ t('payroll.employer.office_social_security_variable_symbol') }}</span>
                <button v-if="office.id > 0" type="button" :class="[btnOutline('success'), 'whitespace-nowrap']" :disabled="!canWrite" @click="openRegistration(office)">
                  <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
                  {{ t('payroll.employer.manage_registration') }}
                </button>
                <span v-else class="text-xs text-neutral-500">{{ t('payroll.employer.registration_after_office_save') }}</span>
              </label>
              <label class="block">
                <span class="mb-1 block text-xs text-neutral-500">{{ t('payroll.employer.office_test_social_security_variable_symbol') }}</span>
                <input v-model="office.test_social_security_variable_symbol" type="text" inputmode="numeric" maxlength="10" :disabled="!canWrite" :aria-invalid="testVsServerError(office) !== null" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 font-mono text-sm text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-50 disabled:text-neutral-500" @input="clearTestVsServerError(office)">
                <span v-if="testVsServerError(office)" class="mt-1 block text-xs text-danger-600">{{ testVsServerError(office) }}</span>
                <span v-else class="mt-1 block text-xs text-neutral-500">{{ t('payroll.employer.office_test_social_security_variable_symbol_hint') }}</span>
              </label>
              <label class="inline-flex min-h-10 cursor-pointer items-center gap-2">
                <input v-model="office.is_active" type="checkbox" :disabled="!canWrite" class="h-4 w-4 rounded border-neutral-300 text-payroll-600 focus:ring-payroll-500" @change="updateOfficeActivity(index)">
                <span class="text-sm text-neutral-700">{{ t('payroll.employer.office_active') }}</span>
              </label>
            </div>
          </article>
        </div>
      </section>

      <template v-if="activeTab === 'institutions'">
        <HealthInsurerAccounts :can-write="canWrite" />
        <AccidentInsuranceRateSettings id="payroll-accident-insurance-rate" class="mt-6 scroll-mt-24" :can-write="canWrite" />
      </template>

      <section
        v-if="activeTab === 'accounting'"
        class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6"
      >
        <div class="mb-5">
          <h2 class="text-lg font-semibold text-neutral-900">{{ t('payroll.employer.accounting_title') }}</h2>
          <p class="mt-1 max-w-3xl text-sm text-neutral-500">{{ t('payroll.employer.accounting_hint') }}</p>
        </div>

        <div class="hidden overflow-x-auto md:block">
          <table class="min-w-full divide-y divide-neutral-200 text-sm">
            <thead>
              <tr class="text-left text-xs uppercase tracking-wide text-neutral-500">
                <th class="px-3 py-2">{{ t('payroll.employer.accounting_relation') }}</th>
                <th class="px-3 py-2">{{ t('payroll.employer.debit') }}</th>
                <th class="px-3 py-2">{{ t('payroll.employer.credit') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="row in accountRows" :key="row.key">
                <th class="px-3 py-3 text-left align-top font-medium text-neutral-900">
                  {{ accountLabel(row.key) }}<RequiredMark v-if="accountRowRequired(row)" />
                  <span v-if="accountRowHint(row.key)" :data-account-row-hint="row.key" class="mt-1 block max-w-72 text-xs font-normal text-neutral-500">{{ accountRowHint(row.key) }}</span>
                </th>
                <td class="px-3 py-3">
                  <div v-if="row.debit" :data-account-key="row.debit" class="min-w-56 max-w-80">
                    <SearchableSelect
                      :model-value="form.accounts[row.debit]"
                      :options="accountOptions(row.debit)"
                      :selected-option="selectedAccountOption(row.debit)"
                      :placeholder="t('payroll.employer.account_placeholder')"
                      :no-results-label="t('payroll.employer.account_no_results')"
                      :clearable="false"
                      :disabled="!canWrite"
                      :invalid="!accountValid(row.debit)"
                      :aria-label="accountAriaLabel(row.key, 'debit')"
                      accent="payroll"
                      input-class="font-mono uppercase"
                      teleport
                      @update:model-value="setAccount(row.debit, $event)"
                    />
                    <p class="mt-1 truncate text-xs" :class="accountValid(row.debit) ? 'text-neutral-500' : 'text-danger-600'">
                      {{ accountHelp(row.debit) }}
                    </p>
                  </div>
                  <span v-else class="text-neutral-400">—</span>
                </td>
                <td class="px-3 py-3">
                  <div v-if="row.credit" :data-account-key="row.credit" class="min-w-56 max-w-80">
                    <SearchableSelect
                      :model-value="form.accounts[row.credit]"
                      :options="accountOptions(row.credit)"
                      :selected-option="selectedAccountOption(row.credit)"
                      :placeholder="t('payroll.employer.account_placeholder')"
                      :no-results-label="t('payroll.employer.account_no_results')"
                      :clearable="NULLABLE_PAYROLL_ACCOUNT_KEYS.has(row.credit)"
                      :disabled="!canWrite"
                      :invalid="!accountValid(row.credit)"
                      :aria-label="accountAriaLabel(row.key, 'credit')"
                      accent="payroll"
                      input-class="font-mono uppercase"
                      teleport
                      @update:model-value="setAccount(row.credit, $event)"
                    />
                    <p class="mt-1 truncate text-xs" :class="accountValid(row.credit) ? 'text-neutral-500' : 'text-danger-600'">
                      {{ accountHelp(row.credit) }}
                    </p>
                  </div>
                  <span v-else class="text-neutral-400">—</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="grid grid-cols-1 gap-3 md:hidden">
          <article v-for="row in accountRows" :key="row.key" class="rounded-lg border border-neutral-200 p-4">
            <h3 class="font-medium text-neutral-900">{{ accountLabel(row.key) }}<RequiredMark v-if="accountRowRequired(row)" /></h3>
            <p v-if="accountRowHint(row.key)" class="mt-1 text-xs text-neutral-500">{{ accountRowHint(row.key) }}</p>
            <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div v-if="row.debit" :data-account-key="row.debit" class="min-w-0">
                <span class="mb-1 block text-xs text-neutral-500">{{ t('payroll.employer.debit') }}</span>
                <SearchableSelect
                  :model-value="form.accounts[row.debit]"
                  :options="accountOptions(row.debit)"
                  :selected-option="selectedAccountOption(row.debit)"
                  :placeholder="t('payroll.employer.account_placeholder')"
                  :no-results-label="t('payroll.employer.account_no_results')"
                  :clearable="false"
                  :disabled="!canWrite"
                  :invalid="!accountValid(row.debit)"
                  :aria-label="accountAriaLabel(row.key, 'debit')"
                  accent="payroll"
                  input-class="font-mono uppercase"
                  @update:model-value="setAccount(row.debit, $event)"
                />
                <p class="mt-1 truncate text-xs" :class="accountValid(row.debit) ? 'text-neutral-500' : 'text-danger-600'">
                  {{ accountHelp(row.debit) }}
                </p>
              </div>
              <div v-if="row.credit" :data-account-key="row.credit" class="min-w-0">
                <span class="mb-1 block text-xs text-neutral-500">{{ t('payroll.employer.credit') }}</span>
                <SearchableSelect
                  :model-value="form.accounts[row.credit]"
                  :options="accountOptions(row.credit)"
                  :selected-option="selectedAccountOption(row.credit)"
                  :placeholder="t('payroll.employer.account_placeholder')"
                  :no-results-label="t('payroll.employer.account_no_results')"
                  :clearable="NULLABLE_PAYROLL_ACCOUNT_KEYS.has(row.credit)"
                  :disabled="!canWrite"
                  :invalid="!accountValid(row.credit)"
                  :aria-label="accountAriaLabel(row.key, 'credit')"
                  accent="payroll"
                  input-class="font-mono uppercase"
                  @update:model-value="setAccount(row.credit, $event)"
                />
                <p class="mt-1 truncate text-xs" :class="accountValid(row.credit) ? 'text-neutral-500' : 'text-danger-600'">
                  {{ accountHelp(row.credit) }}
                </p>
              </div>
            </div>
          </article>
        </div>

        <details data-insurance-accounts :open="hasInsuranceDetails" class="mt-5 rounded-lg border border-neutral-200 p-4">
          <summary class="cursor-pointer font-medium text-neutral-900">{{ t('payroll.employer.insurance_details.title') }}</summary>
          <p class="mt-2 max-w-3xl text-sm text-neutral-500">{{ t('payroll.employer.insurance_details.hint') }}</p>
          <div class="mt-3 divide-y divide-neutral-100">
            <div v-for="(row, label) in insuranceRows" :key="label" class="grid gap-3 py-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
              <h3 class="font-medium text-neutral-900 sm:col-span-2 lg:col-span-1 lg:pt-7">{{ t(`payroll.employer.insurance_details.${label}`) }}</h3>
              <div v-for="(key, kind) in row" :key="key" :data-account-key="key" class="min-w-0">
                <span class="mb-1 block text-xs text-neutral-500">{{ t(`payroll.employer.insurance_details.${kind}`) }}</span>
                <SearchableSelect
                  :model-value="form.accounts[key] || null"
                  :options="accountOptions(key)"
                  :selected-option="selectedAccountOption(key)"
                  :placeholder="t('payroll.employer.account_placeholder')"
                  :no-results-label="t('payroll.employer.account_no_results')"
                  :disabled="!canWrite"
                  :invalid="!accountValid(key)"
                  :aria-label="t('payroll.employer.account_aria_label', {
                    item: t(`payroll.employer.insurance_details.${label}`),
                    side: t(`payroll.employer.insurance_details.${kind}`),
                  })"
                  accent="payroll"
                  input-class="font-mono uppercase"
                  teleport
                  @update:model-value="setAccount(key, $event)"
                />
                <p class="mt-1 truncate text-xs" :class="accountValid(key) ? 'text-neutral-500' : 'text-danger-600'">
                  {{ accountHelp(key) }}
                </p>
              </div>
            </div>
          </div>
        </details>
      </section>

      <section
        v-if="activeTab === 'accounting'"
        class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6"
      >
        <div class="mb-5">
          <h2 class="text-lg font-semibold text-neutral-900">{{ t('payroll.employer.posting_granularity_title') }}</h2>
          <p class="mt-1 max-w-3xl text-sm text-neutral-500">{{ t('payroll.employer.posting_granularity_hint') }}</p>
        </div>
        <label class="block max-w-xl">
          <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.posting_granularity_label') }}</span>
          <select v-model="form.posting_granularity" data-testid="posting-granularity" :disabled="!canWrite" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:bg-neutral-50 disabled:text-neutral-500">
            <option value="summary">{{ t('payroll.employer.posting_granularity_summary') }}</option>
            <option value="employee">{{ t('payroll.employer.posting_granularity_employee') }}</option>
          </select>
        </label>
      </section>

      <EmployerPolicies v-if="activeTab === 'policies'" :can-write="canWrite" :period="String(route.query.period ?? '')" />

      <PayrollAgreementTemplateSettings v-if="activeTab === 'agreement_templates'" :can-write="canWriteAgreementTemplates" />

      <PayrollDimensions v-if="activeTab === 'dimensions'" :can-write="canWrite" />

      <div v-if="activeTab === 'submissions'" class="space-y-6">
        <RegzelProfileSettings :can-write="canWriteSubmissions" />
        <JmhzEmployerAnnualEvidenceSettings :can-write="canWriteSubmissions" />
      </div>

      <PayrollHiddenWarningsPanel v-if="activeTab === 'warnings'" :can-write="canManageWarnings" />

      <div
        v-if="!canWrite && (activeTab === 'employer' || activeTab === 'accounting')"
        class="rounded-xl border border-neutral-200 bg-neutral-50 p-4 text-sm text-neutral-600"
      >
        {{ t('payroll.employer.read_only') }}
      </div>

      <div
        v-else-if="activeTab === 'employer' || activeTab === 'accounting'"
        class="flex flex-wrap justify-end gap-2"
      >
        <button type="button" :class="btnOutline('neutral')" :disabled="saving" @click="load">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
          {{ t('payroll.employer.discard') }}
        </button>
        <button type="button" :class="btnFilled('primary')" :disabled="saving" @click="save">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ saving ? t('common.saving') : t('common.save') }}
        </button>
      </div>
    </template>

    <Modal
      v-if="registrationOffice"
      :title="t('payroll.employer.registration_dialog_title', { office: registrationOffice.name })"
      @close="closeRegistration"
    >
      <div class="space-y-4">
        <p class="text-sm text-neutral-600">{{ t('payroll.employer.registration_dialog_hint') }}</p>
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.registration_effective_from') }}</span>
          <DateInput v-model="registrationForm.effective_from" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm" />
        </label>
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.office_social_security_variable_symbol') }}<RequiredMark /></span>
          <input v-model="registrationForm.social_security_variable_symbol" data-registration-vs type="text" inputmode="numeric" maxlength="10" :aria-invalid="!registrationVsValid || registrationVsServerError !== null" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 font-mono text-sm" @input="registrationVsServerError = null">
          <span
            v-if="!registrationVsValid"
            class="mt-1 block text-xs text-danger-600"
            data-registration-vs-error
          >{{ t('payroll.employer.validation.registration_variable_symbol') }}</span>
          <span
            v-else-if="registrationVsServerError"
            class="mt-1 block text-xs text-danger-600"
            data-registration-vs-server-error
          >{{ registrationVsServerError }}</span>
        </label>
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.employer.registration_source_reference') }}</span>
          <input v-model="registrationForm.source_reference" data-registration-source type="text" maxlength="500" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
          <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.employer.registration_source_reference_hint') }}</span>
        </label>
        <p v-if="registrationHistory.length === 0" class="text-sm text-warning-700">{{ t('payroll.employer.registration_history_empty') }}</p>
        <ul v-else class="divide-y divide-neutral-200 rounded-md border border-neutral-200 text-sm">
          <li v-for="(version, index) in registrationHistory" :key="version.id" class="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
            <span>
              <span class="font-mono">{{ formatDate(version.effective_from) }} · {{ version.social_security_variable_symbol }}</span>
              <span class="ml-2 text-neutral-500">{{ version.source_reference }}</span>
            </span>
            <!--
              Vzít zpět jde jen POSLEDNÍ verze, a jen dokud se o ni nic neopírá.
              Bez toho se špatné datum účinnosti nedalo opravit vůbec: starší
              verze doplnit nejde a novější to nespraví.
            -->
            <button
              v-if="index === newestRegistrationIndex"
              type="button"
              :class="btnOutlineSm('danger')"
              :disabled="registrationSaving"
              data-registration-undo
              @click="undoRegistration(version)"
            >{{ t('payroll.employer.registration_undo') }}</button>
          </li>
        </ul>
      </div>
      <template #footer>
        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" :class="btnOutline('neutral')" @click="closeRegistration">{{ t('common.cancel') }}</button>
          <button
            type="button"
            :class="btnFilled('primary')"
            :disabled="registrationSaving || !registrationVsValid"
            :title="disabledTitle(!registrationVsValid, t('payroll.employer.validation.registration_variable_symbol'))"
            @click="saveRegistration"
          >
            {{ registrationSaving ? t('common.saving') : t('common.save') }}
          </button>
        </div>
      </template>
    </Modal>
  </div>
</template>
