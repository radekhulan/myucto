<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter, type LocationQueryRaw } from 'vue-router'
import { apiErrorMessage } from '@/api/errors'
import FieldNote from '@/components/ui/FieldNote.vue'
import { apiErrorField } from './payrollFieldFeedback'
import PayrollJmhzReturnBar from './PayrollJmhzReturnBar.vue'
import { safeReturnPath } from './jmhzFreezeBlockers'
import {
  payrollApi,
  type PayrollEmployment,
  type PayrollEmploymentCreatePayload,
  type PayrollOfficeOption,
  type PayrollOpenAgreement,
  type PayrollPeopleFilter,
  type PayrollEmploymentStatus,
  type PayrollPerson,
  type PayrollPersonDataGap,
  type PayrollPersonCreatePayload,
  type PayrollPersonEmploymentRef,
  type PayrollPersonListItem,
  type PayrollPersonProfile,
  type PayrollPersonSetupGap,
  type PayrollPersonQuickEditResponse,
  type PayrollRelationType,
  type PayrollVerifiedTriState,
} from '@/api/payroll'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import Modal from '@/components/ui/Modal.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import RowActionsMenu, { type RowAction } from '@/components/ui/RowActionsMenu.vue'
import { parsePayrollAmountToMinor } from './payrollComponentsUi'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { loadPayrollOnboardingDefaults } from '@/composables/usePayrollOffices'
import { useToast } from '@/composables/useToast'
import { healthInsurerOptions } from '@/utils/healthInsurers'
import { czechBirthNumberFacts } from '@/utils/czechBirthNumber'
import { fieldSelector, revealField } from '@/utils/revealField'
import { btnFilled, btnOutline, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import EmptyState from '@/components/ui/EmptyState.vue'
import { useAuthStore } from '@/stores/auth'
import EmploymentCard from './EmploymentCard.vue'
import PayrollAgreementTemplatePicker from './PayrollAgreementTemplatePicker.vue'
import type { PayrollAgreementTemplate } from '@/api/payrollAgreementTemplates'
import JmhzRelationQuestions from './JmhzRelationQuestions.vue'
import PayrollPersonQuickEdit from './PayrollPersonQuickEdit.vue'
import PayrollPersonProfilePanel from './PayrollPersonProfilePanel.vue'
import PayrollPersonDependantsPanel from './PayrollPersonDependantsPanel.vue'
import PayrollPersonTaxableIncomeRequestsPanel from './PayrollPersonTaxableIncomeRequestsPanel.vue'
import PayrollPersonPensionRequestsPanel from './PayrollPersonPensionRequestsPanel.vue'
import PayrollPersonStatutoryEvidencePanel from './PayrollPersonStatutoryEvidencePanel.vue'
import PayrollPersonForeignPermitPanel from './PayrollPersonForeignPermitPanel.vue'
import PersonDataGapBadge from './PersonDataGapBadge.vue'
import DppAnnualHoursBadge from './DppAnnualHoursBadge.vue'
import PersonDataGapSummary from './PersonDataGapSummary.vue'
import { bulkClosureButtonCounts, employmentCodeLabel, isValidPersonalNumber, personalNumberLabel, todayIso } from './employmentLifecycleUi'
import {
  payrollAgendaLabelKey,
  payrollAgendas,
  payrollQueryValue,
  type PayrollAgendaDefinition,
} from './payrollAgendaLinks'
import { payrollPeopleFilterFromQuery } from './payrollRemediationQuery'
import ColumnPicker from '@/components/ui/ColumnPicker.vue'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import SortableTh from '@/components/ui/SortableTh.vue'
import ColumnDragHandle from '@/components/ui/ColumnDragHandle.vue'
import { useColumnDrag } from '@/composables/useColumnDrag'
import { formatDate, formatPeriod } from '@/composables/useFormat'
import { useWindowRefresh } from '@/composables/useWindowRefresh'
import { useTablePrefs, type ColumnDef } from '@/composables/useTablePrefs'
import { ensurePrefsLoaded } from '@/composables/useUserPrefs'
import DateInput from '@/components/ui/DateInput.vue'
import PayrollDeclarationSignBulkDialog from '@/components/payroll/PayrollDeclarationSignBulkDialog.vue'
import PayrollDeclarationSignatureDatesDialog from '@/components/payroll/PayrollDeclarationSignatureDatesDialog.vue'
import PayrollTaxpayerDeclarationDialog from '@/components/payroll/PayrollTaxpayerDeclarationDialog.vue'
import PayrollHealthInsurerBulkDialog from '@/components/payroll/PayrollHealthInsurerBulkDialog.vue'
import PayrollPayoutDefaultsBulkDialog from '@/components/payroll/PayrollPayoutDefaultsBulkDialog.vue'
import PayrollStatutoryBulkDefaultsDialog from '@/components/payroll/PayrollStatutoryBulkDefaultsDialog.vue'
import PayrollWorkplaceBulkFillDialog from '@/components/payroll/PayrollWorkplaceBulkFillDialog.vue'
import PayrollTermsBulkEditDialog from '@/components/payroll/PayrollTermsBulkEditDialog.vue'
import PayrollBulkClosureDialog from '@/components/payroll/PayrollBulkClosureDialog.vue'
import { payrollWorkingPeriod } from './payrollComponentsUi'
import { oldestUnapprovedRunPeriod } from './payrollOpenRunPeriod'
import { providePersonCardSave } from './personCardSave'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const auth = useAuthStore()
const loading = ref(true)
/*
 * Selhalo načtení? Pak o obsahu nevíme NIC — a to je něco jiného než „nic tu
 * není". Toast s chybou za pár vteřin zmizí a bez tohohle příznaku by na
 * obrazovce zůstal prázdný stav, který lže.
 */
const loadFailed = ref(false)
const people = ref<PayrollPersonListItem[]>([])
/*
 * Zúžení i stránkování dělá server. Kdyby zužoval prohlížeč, hledal by jen ve
 * stránce, kterou má právě načtenou, a o člověku ze třetí stránky by tvrdil,
 * že neexistuje.
 */
const pageSize = 25
const offset = ref(0)
const total = ref(0)
const currentPage = computed(() => Math.floor(offset.value / pageSize) + 1)
/*
 * „Firma nikoho nemá" a „zúžení nikoho nenašlo" jsou dvě různé zprávy, ale
 * server na obojí vrací nulu. Rozhoduje se proto zvlášť — viz `load()`.
 */
const hasAnyPeople = ref(false)
const expandedId = ref<number | null>(null)
const details = ref<Record<number, PayrollPerson>>({})
const loadingDetailId = ref<number | null>(null)
const searchQuery = ref('')
// Odkaz z nálezu (kontrola před během → `?filter=blocking_data`) otevře
// seznam rovnou zúžený.
const peopleFilter = ref<PayrollPeopleFilter>(payrollPeopleFilterFromQuery(route.query))
/*
 * Zúžení na osoby jednoho nálezu kontroly před během (`?filter=run_finding`).
 * Kód nálezu, období a datum výplaty nese odkaz z přehledu nálezů; server podle
 * nich vybere osoby týmž snímkem, jakým nález vznikl. Bez nich zúžení nedává
 * smysl, proto se v nabídce filtru ukazuje jen tehdy, když je zapnuté odkazem.
 */
const runFinding = (() => {
  const finding = payrollQueryValue(route.query, 'finding')
  const period = payrollQueryValue(route.query, 'period')
  if (peopleFilter.value !== 'run_finding' || finding === null || period === null) return null
  return { finding, period, payment_date: payrollQueryValue(route.query, 'payment_date') ?? undefined }
})()
if (peopleFilter.value === 'run_finding' && runFinding === null) peopleFilter.value = 'active'
const narrowed = computed(
  () => peopleFilter.value !== 'all' || searchQuery.value.trim() !== '',
)
const showEmployeeForm = ref(false)
const employeeFirstName = ref<HTMLInputElement | null>(null)
const savingEmployee = ref(false)
const employeeError = ref('')
const createdEmployeeId = ref<number | null>(null)
const creatingForId = ref<number | null>(null)
const savingNew = ref(false)
const newEmployment = ref<PayrollEmploymentCreatePayload | null>(null)
const newEmploymentMonthlyGross = ref<number | null>(null)
const newEmploymentHourlyRate = ref('')
function isAgreementRelation(relation: PayrollRelationType | undefined): relation is 'dpp' | 'dpc' {
  return relation === 'dpp' || relation === 'dpc'
}

type AgreementDraftTerms = Pick<PayrollEmploymentCreatePayload['terms'],
  'remuneration_type' | 'remuneration_basis_kind' | 'remuneration_basis' | 'weekly_hours' | 'work_place' | 'regular_workplace'>
const newEmploymentBeforeTemplate = ref<{
  terms: AgreementDraftTerms
  monthlyGross: number | null
  hourlyRate: string
} | null>(null)

watch(() => newEmployment.value?.relation_type, (relationType, previous) => {
  const baseline = newEmploymentBeforeTemplate.value
  if (newEmployment.value && baseline) {
    Object.assign(newEmployment.value.terms, baseline.terms)
    newEmploymentMonthlyGross.value = baseline.monthlyGross
    newEmploymentHourlyRate.value = baseline.hourlyRate
    newEmploymentBeforeTemplate.value = null
  }
  if (newEmployment.value && previous !== undefined && isAgreementRelation(relationType) !== isAgreementRelation(previous)) {
    const terms = newEmployment.value.terms
    if (isAgreementRelation(relationType) && terms.weekly_hours === '40.00') terms.weekly_hours = null
    if (!isAgreementRelation(relationType) && !terms.weekly_hours?.trim()) terms.weekly_hours = '40.00'
  }
  if (newEmployment.value?.terms.remuneration_type === 'hourly' && !['employment', 'small_scale_employment', 'dpp', 'dpc'].includes(relationType ?? '')) {
    newEmployment.value.terms.remuneration_type = null
    newEmployment.value.terms.hourly_rate_minor = null
  }
})
/*
 * Podklad hodinového sjednání se předvyplní stejně jako na kartě vztahu:
 * DPP a DPČ dohoda, pracovní poměr mzdový výměr účinný ode dne nástupu.
 * Předvyplněný text sleduje druh vztahu a datum, dokud ho nikdo nepřepíše.
 */
let newEmploymentPrefilledBasis: string | null = null
watch(() => [newEmployment.value?.terms.remuneration_type, newEmployment.value?.relation_type, newEmployment.value?.terms.planned_start_on] as const, ([type, relation, start], previous) => {
  const draft = newEmployment.value
  if (!draft || type !== 'hourly' || newEmploymentBeforeTemplate.value !== null
    || !['employment', 'small_scale_employment', 'dpp', 'dpc'].includes(relation ?? '')) return
  const agreement = relation === 'dpp' || relation === 'dpc'
  const relationChanged = previous !== undefined && previous[1] !== relation
  if (!draft.terms.remuneration_basis_kind || (relationChanged && draft.terms.remuneration_basis_kind === (agreement ? 'wage_statement' : 'agreement'))) {
    draft.terms.remuneration_basis_kind = agreement ? 'agreement' : 'wage_statement'
  }
  const current = (draft.terms.remuneration_basis ?? '').trim()
  if (current !== '' && current !== newEmploymentPrefilledBasis) return
  newEmploymentPrefilledBasis = agreement
    ? t(`payroll.people.remuneration.basis_default_${relation}`)
    : start ? t('payroll.people.remuneration.basis_default_wage_statement', { date: formatDate(start) }) : null
  draft.terms.remuneration_basis = newEmploymentPrefilledBasis
})
const newEmploymentError = ref('')
/*
 * Otevřené DPP osoby, kvůli kterým server novou DPP nezaložil (409
 * `open_agreement_exists`). Formulář pak nabídne použít otevřenou dohodu,
 * nebo výslovně založit novou; změna druhu nebo dat volbu zahodí.
 */
const newEmploymentOpenAgreements = ref<PayrollOpenAgreement[]>([])
watch(() => [newEmployment.value?.relation_type, newEmployment.value?.terms.planned_start_on, newEmployment.value?.terms.fixed_term_end_on], () => {
  newEmploymentOpenAgreements.value = []
})
/*
 * Pole nového vztahu, kvůli kterému založení neprošlo — lokální kontrola nebo
 * `error.details.field` ze serveru. Pole, které formulář nemá (pracoviště,
 * kódy JMHZ), zůstává jen v souhrnné hlášce; doplní se pak na kartě vztahu.
 */
const NEW_EMPLOYMENT_FIELD_TARGETS: Record<string, string> = {
  remuneration_type: 'new-employment-remuneration-type',
  hourly_rate_minor: 'new-employment-hourly-rate',
  remuneration_basis_kind: 'new-employment-remuneration-basis-kind',
  remuneration_basis: 'new-employment-remuneration-basis',
  monthly_gross_minor: 'new-employment-monthly-gross',
  office_id: 'new-employment-office',
  weekly_hours: 'new-employment-weekly-hours',
  planned_start_on: 'new-employment-planned-start',
  fixed_term_end_on: 'new-employment-fixed-end',
}
const newEmploymentInvalidField = ref<string | null>(null)
function newEmploymentFieldClass(field: string): string {
  return newEmploymentInvalidField.value === field ? 'border-danger-500' : 'border-neutral-300'
}
function newEmploymentFieldError(field: string): string | null {
  return newEmploymentInvalidField.value === field && newEmploymentError.value !== '' ? newEmploymentError.value : null
}
function rejectNewEmploymentField(field: string, message: string): void {
  newEmploymentError.value = message
  newEmploymentInvalidField.value = field
  const target = NEW_EMPLOYMENT_FIELD_TARGETS[field]
  if (target) void nextTick(() => revealField(`[data-test="${target}"]`))
}
watch(() => [newEmployment.value?.terms.remuneration_type, newEmploymentHourlyRate.value, newEmploymentMonthlyGross.value, newEmployment.value?.terms.remuneration_basis_kind, newEmployment.value?.terms.remuneration_basis, newEmployment.value?.terms.office_id, newEmployment.value?.terms.weekly_hours, newEmployment.value?.terms.planned_start_on, newEmployment.value?.terms.fixed_term_end_on], () => {
  newEmploymentInvalidField.value = null
})
const advancedProfileOpen = ref(false)
const personProfilePanel = ref<InstanceType<typeof PayrollPersonProfilePanel> | null>(null)
const deletingPerson = ref(false)
const canCreatePerson = computed(() => auth.canWrite('payroll.person.write'))
/*
 * Hromadné doplnění výchozí zákonné evidence. Seznam stránkuje a zužuje
 * server, takže ID celého filtru prohlížeč nezná; náhled proto bere osoby
 * s pracovním vztahem ve zvoleném měsíci (stejný výběr jako mzdový běh)
 * a nevhodné sám vyřadí s důvodem.
 */
const statutoryBulkOpen = ref(false)
// Proklik z kontroly běhu nese `period` běhu; dialogy pak pracují s ním,
// ne se zpracovávaným měsícem.
const bulkQueryPeriod = typeof route.query.period === 'string' && /^\d{4}-(0[1-9]|1[0-2])$/.test(route.query.period)
  ? route.query.period
  : null
const bulkPeriod = ref(bulkQueryPeriod ?? payrollWorkingPeriod())
const statutoryBulkEffectiveOn = computed(() => `${bulkPeriod.value}-01`)
/** Období mzdového běhu, ke kterému se hromadné opravy vztahují; `null` = žádný neschválený běh. */
const bulkRunPeriod = ref<string | null>(bulkQueryPeriod)
// Bez období v odkazu platí nejstarší měsíc, který ještě čeká na schválení
// mzdového běhu, ne měsíc podle dneška.
const bulkPeriodResolved: Promise<void> = bulkQueryPeriod !== null
  ? Promise.resolve()
  : oldestUnapprovedRunPeriod()
    .then((found) => {
      if (found === null) return
      bulkPeriod.value = found
      bulkRunPeriod.value = found
    })
    .catch(() => {})

function openWithBulkPeriod(open: () => void): void {
  void bulkPeriodResolved.then(open)
}
const workplaceBulkOpen = ref(false)
const termsBulkOpen = ref(false)
const bulkClosureOpen = ref(false)
/**
 * Období mzdového běhu, ke kterému se hromadné ukončení vztahuje: z odkazu
 * (`?bulk=closure&period=RRRR-MM`), z nabídky „Další funkce" nejstarší
 * neschválený běh. Bez neschváleného běhu předvybírá všechny uplynulé konce.
 */
const bulkClosurePeriod = ref<string | null>(null)
// Počet vztahů k ukončení na tlačítku; výpadek náhledu tlačítko neschová.
const bulkClosureCount = ref<number | null>(null)
// Dohody, které akce ani noční úloha neukončí (práce nebo mzda po konci);
// čekají na rozhodnutí účetní, takže tlačítko se kvůli nim neschovává.
const bulkClosureBlocked = ref(0)
// Po importu hlášení JMHZ (nenese pojišťovnu) sem vede proklik `?bulk=health_insurer`.
const healthInsurerBulkOpen = ref(false)
// Z hromadného doplnění evidence (i na této stránce) vede proklik `?bulk=declaration_signed`.
const declarationSignBulkOpen = ref(false)
const declarationSignatureDatesOpen = ref(false)
const taxpayerDeclarationsOpen = ref(false)
const declarationSignaturePeriod = computed(() => {
  const period = payrollQueryValue(route.query, 'period')
  return period !== null && /^\d{4}-(0[1-9]|1[0-2])$/.test(period) ? period : undefined
})
// Nález kontroly běhu posílá i osoby, kterých se týká (`?employees=1,2`);
// bez nich dialog nabídne všechny osoby roku.
function bulkEmployeeIds(kind: string): number[] | null {
  const raw = route.query.employees
  if (route.query.bulk !== kind || typeof raw !== 'string') return null
  const ids = raw.split(',').map(Number).filter(id => Number.isInteger(id) && id > 0)
  return ids.length > 0 ? ids : null
}
const declarationSignEmployeeIds = computed(() => bulkEmployeeIds('declaration_signed'))
const payoutDefaultsOpen = ref(false)
const payoutDefaultsEmployeeIds = ref<number[] | null>(null)
const canWritePerson = computed(() => auth.canWrite('payroll.person.write'))
// Z nálezu kontroly běhu: dialog výchozích údajů nabídne tytéž osoby jako tlačítko.
const statutoryBulkEmployeeIds = ref<number[] | null>(bulkEmployeeIds('statutory_defaults'))
const canWriteEmployment = computed(() => auth.canWrite('payroll.employment.write'))
const canQuickEditPerson = computed(() =>
  auth.canWrite('payroll.person.write')
  && auth.canWrite('payroll.employment.write'),
)

/*
 * `?bulk=<druh>` otevře hromadnou opravu z „Další funkce" — vedou sem
 * proklik po importu JMHZ, z doplnění evidence i z nálezu kontroly běhu.
 * Každý dialog se otevře jen s tím právem, se kterým ho nabízí i nabídka.
 */
/**
 * Kam se vrátit po zavření hromadného dialogu otevřeného odkazem (`?back=`).
 * Z kontroly mzdového běhu vedlo „Zavřít" na seznam zaměstnanců a účetní
 * hledala cestu zpět do běhu.
 */
const bulkBackPath = ref<string | null>(null)

function openBulkFromQuery(bulk: unknown) {
  bulkBackPath.value = typeof bulk === 'string' ? safeReturnPath(route.query.back) : null
  if (bulk === 'declaration_signed' && canCreatePerson.value) {
    statutoryBulkOpen.value = false
    declarationSignBulkOpen.value = true
  } else if (bulk === 'tax_declaration_signed_on' && canWritePerson.value) {
    declarationSignatureDatesOpen.value = true
  } else if (bulk === 'statutory_defaults' && canCreatePerson.value) {
    statutoryBulkEmployeeIds.value = bulkEmployeeIds('statutory_defaults')
    openWithBulkPeriod(() => { statutoryBulkOpen.value = true })
  } else if (bulk === 'health_insurer' && canQuickEditPerson.value) {
    openWithBulkPeriod(() => { healthInsurerBulkOpen.value = true })
  } else if (bulk === 'workplace' && canWriteEmployment.value) {
    openWithBulkPeriod(() => { workplaceBulkOpen.value = true })
  } else if (bulk === 'payout_defaults' && canWritePerson.value) {
    payoutDefaultsEmployeeIds.value = bulkEmployeeIds('payout_defaults')
    payoutDefaultsOpen.value = true
  } else if (bulk === 'closure' && canWriteEmployment.value) {
    const linked = payrollQueryValue(route.query, 'period')
    bulkClosurePeriod.value = linked !== null && /^\d{4}-(0[1-9]|1[0-2])$/.test(linked) ? linked : null
    bulkClosureOpen.value = true
  }
}
openBulkFromQuery(route.query.bulk)
watch(() => route.query.bulk, openBulkFromQuery)
// `?bulk=` je jednorázový povel: po zavření dialogu z adresy zmizí, jinak by
// druhý proklik na tentýž odkaz adresu nezměnil a dialog se znovu neotevřel.
watch(
  () => statutoryBulkOpen.value || declarationSignBulkOpen.value || declarationSignatureDatesOpen.value || healthInsurerBulkOpen.value
    || workplaceBulkOpen.value || bulkClosureOpen.value || payoutDefaultsOpen.value,
  (open, wasOpen) => {
    if (open || !wasOpen) return
    const back = bulkBackPath.value
    bulkBackPath.value = null
    if (back !== null) {
      void router.push(back)
      return
    }
    if (route.query.bulk === undefined && route.query.employees === undefined) return
    const query = { ...route.query }
    delete query.bulk
    delete query.employees
    delete query.back
    void router.replace({ query })
  },
)
const relationTypes: PayrollRelationType[] = [
  'employment',
  'small_scale_employment',
  'dpp',
  'dpc',
  'partner_dependent',
  'statutory_body',
]
/*
 * Zúžení dělá SERVER (viz `payrollApi.people`). Filtrovat v prohlížeči by
 * znamenalo hledat jen v načtené stránce — a účetní, která si chce vypsat
 * všechny lidi s chybějícími údaji, by o těch z druhé stránky nevěděla.
 *
 * „Vyžaduje doplnění" (`needs_setup`) z nabídky zmizelo: byl to užší pohled
 * nad pěticí podmínek uložení profilu, který o chybějící pojišťovně nebo
 * daňové rezidenci mlčel. Server ho pořád přijímá kvůli starším odkazům.
 */
const filterOptions = computed(() => [
  { value: 'active' as const, label: t('payroll.people.filters.active') },
  { value: 'all' as const, label: t('payroll.people.filters.all') },
  { value: 'needs_data' as const, label: t('payroll.people.filters.needs_data') },
  { value: 'blocking_data' as const, label: t('payroll.people.filters.blocking_data') },
  { value: 'tax_declaration_signed_on' as const, label: t('payroll.people.filters.tax_declaration_signed_on') },
  { value: 'dpp_hours_limit' as const, label: t('payroll.people.filters.dpp_hours_limit') },
  ...(peopleFilter.value === 'run_finding'
    ? [{ value: 'run_finding' as const, label: t('payroll.people.filters.run_finding') }]
    : []),
])
const relationOptions = computed(() => relationTypes.map(type => ({
  value: type,
  label: relationLabel(type),
})))
/**
 * Mzdové účtárny pro výběr u nového vztahu.
 *
 * Nabízejí se jen firmě, která má víc než jednu aktivní účtárnu — jinak by to
 * bylo pole s jedinou možností, kterou stejně dosadí server (výchozí účtárna
 * zaměstnavatele). Firmě s víc účtárnami je naopak bez výběru nutil první vztah
 * na výchozí a opravit se to dalo až novou verzí podmínek.
 */
const offices = ref<PayrollOfficeOption[]>([])
const officeOptions = computed(() => (offices.value.length > 1
  ? offices.value.map(office => ({
    value: office.id,
    label: office.name,
    secondary: office.code,
  }))
  : []))
function officeOption(id: number | null | undefined) {
  return officeOptions.value.find(option => option.value === id) ?? null
}
const selectedOfficeOption = computed(
  () => officeOption(newEmployment.value?.terms.office_id),
)
/**
 * Zakládání zaměstnance je JEDEN formulář, ne dva kroky.
 *
 * Nahoře je minimum, které server vyžaduje (jméno, druh vztahu, nástup);
 * ve sbalitelné části „Další údaje" je zbytek, který dřív šlo doplnit až
 * po založení na kartě: rodné číslo, datum narození, mzda, úvazek, mzdová
 * účtárna a zdravotní pojišťovna. Nic z toho uložení neblokuje.
 *
 * JMÉNO SE ZADÁVÁ PO ČÁSTECH a `full_name` se z nich SKLÁDÁ — proto tu není
 * vlastní pole. Historická identita potřebuje křestní jméno a příjmení zvlášť
 * (bez nich měsíční JMHZ hlásí „Historická identita nemá explicitní jméno
 * a příjmení") a server si je z `full_name` domýšlet nesmí (migrace 1272).
 * Zbývaly tedy dvě možnosti: tři pole (celé jméno + obě části), nebo dvě
 * a `full_name` odvodit. Vyhrály dvě — účetní píše jméno jednou místo dvakrát
 * a celé jméno nemůže rozejít s částmi, ze kterých vzniklo. Opačný směr, tedy
 * rozpad celého jména na části, by byl HÁDÁNÍ a ten zůstává zakázaný. Kdo
 * potřebuje titul nebo jinou podobu celého jména, upraví ho na kartě osoby.
 */
const employeeForm = reactive({
  first_name: '',
  last_name: '',
  /** Předvyplňuje se příjmením, dokud ho uživatel sám nepřepíše. */
  birth_surname: '',
  birth_date: '',
  birth_number: '',
  relation_type: 'employment' as PayrollRelationType,
  planned_start_on: todayIso(),
  fixed_term_end_on: '',
  employment_code: '',
  monthly_gross: null as number | null,
  weekly_hours: '40.00',
  office_id: null as number | null,
  health_insurer_code: '',
  /*
   * Tři otázky pro měsíční hlášení ČSSZ. Předvybrané „ne" je pravda u drtivé
   * většiny firem — a hlavně: ptáme se TEĎ, ne až u zmrazení hlášení, kde to
   * účetní nepustilo dál a nebylo poznat, kde se to vyplňuje.
   */
  jmhz_apz_contribution_status: 'no' as PayrollVerifiedTriState,
  jmhz_apz_instrument_code: null as string | null,
  jmhz_functional_benefits_status: 'no' as PayrollVerifiedTriState,
  jmhz_temporary_assignment_status: 'no' as PayrollVerifiedTriState,
})
const insurerOptions = healthInsurerOptions()
interface EmployeeAgreementDraft {
  remunerationType: 'hourly' | 'monthly' | null
  amount: string
  basis: string
  weeklyHours: string
  workPlace: string
  regularWorkplace: string
}

function emptyEmployeeAgreement(): EmployeeAgreementDraft {
  return { remunerationType: null, amount: '', basis: '', weeklyHours: '', workPlace: '', regularWorkplace: '' }
}

const employeeAgreement = ref<EmployeeAgreementDraft | null>(null)
const appliedEmployeeTemplate = ref<PayrollAgreementTemplate | null>(null)
watch(() => employeeForm.relation_type, (relation) => {
  appliedEmployeeTemplate.value = null
  employeeAgreement.value = isAgreementRelation(relation) ? emptyEmployeeAgreement() : null
}, { flush: 'sync' })

function changeEmployeeAgreementMode(mode: Event): void {
  const agreement = employeeAgreement.value
  if (!agreement) return
  const value = (mode.target as HTMLSelectElement).value
  agreement.remunerationType = value === 'hourly' || value === 'monthly' ? value : null
  agreement.amount = ''
  agreement.basis = ''
}

function templateAmount(template: PayrollAgreementTemplate): string {
  const minor = template.remuneration_type === 'hourly' ? template.hourly_rate_minor : template.monthly_gross_minor
  return minor === null ? '' : (minor / 100).toFixed(2)
}

function employeeAgreementFromTemplate(template: PayrollAgreementTemplate): EmployeeAgreementDraft {
  return {
    remunerationType: template.remuneration_type,
    amount: templateAmount(template),
    basis: '',
    weeklyHours: template.weekly_hours ?? '',
    workPlace: template.work_place ?? '',
    regularWorkplace: template.regular_workplace ?? '',
  }
}

function applyEmployeeAgreement(template: PayrollAgreementTemplate) {
  if (employeeForm.relation_type !== template.relation_type || savingEmployee.value) return
  appliedEmployeeTemplate.value = template
  employeeAgreement.value = employeeAgreementFromTemplate(template)
}

/**
 * Rodné příjmení jde s příjmením, dokud do něj uživatel nesáhne — registrace
 * u ČSSZ ho vyžaduje a u prvotního zadání je skoro vždycky stejné.
 */
const birthSurnameFollowsLastName = ref(true)
watch(() => employeeForm.last_name, (lastName) => {
  if (birthSurnameFollowsLastName.value) employeeForm.birth_surname = lastName
})
function onNewEmployeeBirthSurnameInput() {
  birthSurnameFollowsLastName.value = false
}

/**
 * Datum narození z rodného čísla. Doplní se jen do prázdného pole, případně
 * přepíše hodnotu, kterou sem předtím doplnilo samo (oprava překlepu v RČ),
 * nikdy datum, které uživatel napsal ručně.
 */
const derivedBirthDate = ref('')
watch(() => employeeForm.birth_number, (birthNumber) => {
  const facts = czechBirthNumberFacts(birthNumber)
  if (facts === null) return
  if (employeeForm.birth_date === '' || employeeForm.birth_date === derivedBirthDate.value) {
    employeeForm.birth_date = facts.birthDate
    derivedBirthDate.value = facts.birthDate
  }
})
/** Celé jméno vzniká spojením zadaných částí, nikdy naopak — viz komentář výš. */
const newEmployeeFullName = computed(
  () => [employeeForm.first_name.trim(), employeeForm.last_name.trim()]
    .filter(part => part !== '')
    .join(' '),
)
const selectedNewEmployeeOffice = computed(() => officeOption(employeeForm.office_id))
/** Prázdné osobní číslo je v pořádku (server ho přidělí), jen zadané se kontroluje. */
const newEmployeeCodeInvalid = computed(() =>
  employeeForm.employment_code.trim() !== ''
  && !isValidPersonalNumber(employeeForm.employment_code),
)
/**
 * Editace osoby je vlastní POHLED, ne panel nad seznamem.
 *
 * Dřív zůstal seznam pod formulářem viditelný, takže vedle upravované osoby
 * svítily i ostatní a nebylo poznat, koho se editace týká. Seznam se proto během
 * editace schová a nahoře je vidět, koho upravuji.
 *
 * Zůstáváme u jedné komponenty a jen přepínáme pohled (místo vlastní routy
 * `/payroll/people/:id`): detail osoby je poskládaný ze čtyř panelů, které si
 * navzájem předávají stav (`updateQuickEdit`, `updateEmployment`, `startCreate`),
 * a jejich rozpojení do samostatné routy by znamenalo přepsat půlku komponenty.
 * Adresa přesto zůstává sdílitelná: výběr se zrcadlí do `?person=<id>`, takže
 * odkaz i tlačítko Zpět v prohlížeči fungují.
 */
const selectedDetail = computed<PayrollPerson | null>(
  () => (expandedId.value === null ? null : details.value[expandedId.value] ?? null),
)
/*
 * Řádek stránky je čerstvější, ale osoba otevřená z deep-linku na stránce být
 * nemusí — pak platí načtený detail. Bez toho by u ní chybělo rozhodnutí
 * o smazatelnosti a nabídka akcí by byla chudší jen kvůli tomu, odkud se
 * obrazovka otevřela.
 */
const selectedPerson = computed<PayrollPersonListItem | null>(
  () => people.value.find(item => item.id === expandedId.value) ?? selectedDetail.value,
)
const editing = computed(() => expandedId.value !== null)
const employmentSection = ref<HTMLElement | null>(null)
const createdEmploymentNeedsStart = computed(() => canWriteEmployment.value && selectedDetail.value?.employments.some(employment =>
  (employment.status === 'planned' || employment.status === 'preregistered')
    && employment.start_date !== null && employment.start_date <= todayIso(),
) === true)


/*
 * Řadí SERVER (stránkuje, takže řazení v prohlížeči by seřadilo jen stránku).
 * Klíče sloupců jsou zároveň klíče řazení v `PayrollPeopleRepository::LIST_SORTS`.
 * Bez zvoleného řazení platí příjmení a jméno. Sloupec akcí není v seznamu:
 * stojí vždy na konci a přesouvat ani skrývat ho nejde.
 */
const COLUMNS: ColumnDef[] = [
  { key: 'last_name', labelKey: 'payroll.people.columns.last_name', required: true, sortable: true },
  { key: 'first_name', labelKey: 'payroll.people.columns.first_name', sortable: true },
  { key: 'full_name', labelKey: 'payroll.people.columns.full_name', sortable: true, defaultHidden: true },
  { key: 'personal_number', labelKey: 'payroll.people.columns.personal_number', sortable: true, defaultHidden: true },
  { key: 'status', labelKey: 'payroll.people.columns.status', sortable: true },
  { key: 'relations', labelKey: 'payroll.people.columns.relations', sortable: true },
  { key: 'count', labelKey: 'payroll.people.columns.count', sortable: true, defaultHidden: true },
  { key: 'start_date', labelKey: 'payroll.people.columns.start_date', sortable: true, defaultHidden: true },
  { key: 'end_date', labelKey: 'payroll.people.columns.end_date', sortable: true, defaultHidden: true },
  { key: 'birth_date', labelKey: 'payroll.people.columns.birth_date', sortable: true, defaultHidden: true },
  { key: 'position', labelKey: 'payroll.people.columns.position', sortable: true, defaultHidden: true },
  // Kontakty jsou šifrované; sloupce existují jen pro toho, kdo smí citlivé
  // údaje osoby číst, a server je dešifruje jen tehdy, když jsou zapnuté.
  { key: 'email', labelKey: 'payroll.people.columns.email', defaultHidden: true, available: () => canReadSensitive.value },
  { key: 'phone', labelKey: 'payroll.people.columns.phone', defaultHidden: true, available: () => canReadSensitive.value },
]
const canReadSensitive = computed(() => auth.canRead('payroll.person.read_sensitive'))
const NOT_SORTABLE_COLUMNS = ['email', 'phone']
const RIGHT_ALIGNED_COLUMNS = ['count']
const tbl = useTablePrefs('payroll-people', COLUMNS)
const columnDrag = useColumnDrag(tbl)
const visibleColumns = computed(() => tbl.orderedColumns.value.filter(column => tbl.isVisible(column.key)))
/*
 * Kontakty se dešifrují (a zapisují do auditu) jen se zapnutým sloupcem. Po jeho
 * zapnutí je stránka musí načíst znovu, vypnutí nic nepotřebuje.
 */
const contactsShown = computed(() => tbl.isVisible('email') || tbl.isVisible('phone'))
watch(contactsShown, (shown) => {
  if (shown && tbl.ready.value) void load()
})
// Uložené řazení podle sloupce, který stránka už nemá, by server odmítl.
const activeSort = computed(() => {
  const sort = tbl.sort.value
  return sort && COLUMNS.some(column => column.key === sort.key && column.sortable) ? sort : null
})

/*
 * Osoba bez strukturovaného jména (starší záznam) má jen celé jméno. Do sloupce
 * Příjmení jde pak celé, aby řádek nezůstal bez odkazu na kartu — server ji
 * podle něj i řadí.
 */
function personLastName(person: PayrollPersonListItem): string {
  const last = person.last_name?.trim() ?? ''
  return last !== '' ? last : person.full_name
}

function personFirstName(person: PayrollPersonListItem): string {
  return (person.last_name?.trim() ?? '') !== '' ? (person.first_name?.trim() ?? '') : ''
}

function onSortToggle(key: string) {
  tbl.toggleSort(key)
  reloadFromFirstPage()
}

function clearSort() {
  tbl.clearSort()
  reloadFromFirstPage()
}

/**
 * Hlavička bere přednostně načtený detail — je čerstvější než řádek seznamu.
 * Jméno je ZOBRAZOVANÉ (`full_name`), ne strukturované: osoba může mít vyplněné
 * jen celé jméno a pole Jméno/Příjmení prázdná, a hlavička by pak byla anonymní.
 */
const selectedSummary = computed<PayrollPersonListItem | null>(
  () => selectedDetail.value ?? selectedPerson.value,
)
const selectedName = computed(() => selectedSummary.value?.full_name ?? '')
const selectedEmploymentCount = computed(
  () => selectedDetail.value?.employments.length
    ?? selectedPerson.value?.employment_count
    ?? 0,
)
const quickEditSection = ref<HTMLElement | null>(null)

/*
 * Jedno společné Uložit pro celou kartu osoby (viz `personCardSave.ts`).
 * Karta se zavírá, přepíná nebo opouští jen přes dotaz, pokud v ní zůstala
 * neuložená práce — dřív tiše zmizela.
 */
const cardSave = providePersonCardSave({
  onStopped: (section) => {
    const reason = section.problem?.().trim() ?? ''
    toast.error(reason === ''
      ? t('payroll.people.card_save.stopped', { section: section.label() })
      : t('payroll.people.card_save.stopped_reason', {
          section: section.label(),
          reason: /[.!?]$/.test(reason) ? reason : `${reason}.`,
        }))
  },
})
const statutoryPanel = ref<InstanceType<typeof PayrollPersonStatutoryEvidencePanel> | null>(null)
const selectedEmploymentStartOn = computed(() => {
  const starts = (selectedDetail.value?.employments ?? [])
    .filter(employment => !['archived', 'no_show'].includes(employment.status))
    .map(employment => employment.start_date)
    .filter((start): start is string => typeof start === 'string' && start !== '')
    .sort()
  return starts[0] ?? null
})
const unsavedSectionLabels = computed(() => cardSave.dirtySections.value.map(section => section.label()))

function confirmDiscardCardChanges(): boolean {
  if (!cardSave.hasChanges.value) return true
  if (!window.confirm(t('payroll.people.card_save.discard_confirm', {
    sections: unsavedSectionLabels.value.join(', '),
  }))) return false
  cardSave.discardAll()
  return true
}

async function saveCard() {
  if (!cardSave.hasChanges.value) return
  await cardSave.saveAll()
}

function onBeforeUnload(event: BeforeUnloadEvent) {
  if (!cardSave.hasChanges.value) return
  event.preventDefault()
  event.returnValue = ''
}

onBeforeRouteLeave(() => confirmDiscardCardChanges())
onBeforeRouteUpdate((to, from) => {
  if (to.query.person === from.query.person) return true
  return confirmDiscardCardChanges()
})
window.addEventListener('beforeunload', onBeforeUnload)
onBeforeUnmount(() => window.removeEventListener('beforeunload', onBeforeUnload))

function backToList() {
  if (!confirmDiscardCardChanges()) return
  expandedId.value = null
  advancedProfileOpen.value = false
  creatingForId.value = null
  newEmployment.value = null
}

/*
 * Výběr se zrcadlí do adresy, aby šel poslat a uložit do záložek. Hledání ani
 * filtr se přitom nikde neresetují — návrat zpět je proto zachová.
 *
 * Otevření detailu MUSÍ být `push`, zavření `replace`. Dřív se obojí dělalo
 * `replace`em a otevření tím přepsalo položku historie se seznamem: v historii
 * po seznamu nezůstalo `/payroll/people`, ale rovnou `/payroll/people?person=1`,
 * takže tlačítko Zpět skočilo o krok dál — z detailu rovnou na `/payroll`.
 *
 * Zavření naopak `replace` zůstává: kdyby i ono pushovalo, vrátilo by Zpět ze
 * seznamu zpátky do detailu, který uživatel právě zavřel. Přepnutí mezi dvěma
 * osobami je skutečná navigace mezi dvěma obrazovkami, proto taky `push`;
 * řetěz to nenafoukne, protože při otevřeném detailu není seznam vidět a další
 * osoba se dá vybrat jen cíleným odkazem.
 *
 * Deep-link `?person=1` se do historie nepřidává podruhé — adresa už tu hodnotu
 * nese, takže se hlídač vrátí hned na prvním řádku.
 */
watch(expandedId, (value) => {
  const person = value === null ? undefined : String(value)
  if ((route.query.person ?? undefined) === person) return
  const target = { query: { ...route.query, person } }
  void (value === null ? router.replace(target) : router.push(target))
})

const personDeleteCascade = computed<string>(() => {
  const cascade = selectedPerson.value?.delete_cascade ?? {}
  return Object.entries(cascade)
    .filter(([, count]) => count > 0)
    .map(([key, count]) => t(`payroll.people.delete.person_cascade.${key}`, { count }, count))
    .join(', ')
})

const personDeleteBlocker = computed(() => selectedPerson.value?.delete_blocker ?? null)

/**
 * Smazání osoby se potvrzuje dál — vratné to není. Odchází s ní i všechno
 * navázané (proto `person_cascade`) a znovu založená osoba by měla nové id,
 * takže by se na ni nenapojily ani doklady, ani mzdové snímky. Dialog už
 * pojmenovává osobu i to, co s ní odejde, takže tady zůstává beze změny.
 */
async function removePerson() {
  const person = selectedPerson.value
  if (!person || deletingPerson.value || !person.can_delete) return
  const summary = personDeleteCascade.value
  const question = summary === ''
    ? t('payroll.people.delete.person_confirm_empty', { name: selectedName.value })
    : t('payroll.people.delete.person_confirm', { name: selectedName.value, summary })
  if (!window.confirm(question)) return

  deletingPerson.value = true
  try {
    await payrollApi.deletePerson(person.id)
    backToList()
    delete details.value[person.id]
    people.value = people.value.filter(item => item.id !== person.id)
    // Bez tohohle by pager dál počítal se smazanou osobou a nabídl stránku navíc.
    total.value = Math.max(0, total.value - 1)
    // Prázdno pod zúžením ještě neznamená, že firma nikoho nemá.
    if (!narrowed.value) hasAnyPeople.value = total.value > 0
    toast.success(t('payroll.people.delete.person_done'))
  } catch (error) {
    toast.error(apiErrorMessage(error, t('payroll.people.mutation_failed')))
  } finally {
    deletingPerson.value = false
  }
}

// Hromadné úpravy se nedělají každý měsíc, proto jsou v „Další funkce". Skončené
// dohody k ukončení jsou ale úkol, který čeká, a ten se schovávat nesmí.
const peopleBulkActions = computed<ActionItem[]>(() => [
  {
    key: 'bulk-closure',
    label: bulkClosureBlocked.value
      ? t('payroll.bulk_closure.open_count_review', { count: bulkClosureCount.value ?? 0, blocked: bulkClosureBlocked.value })
      : bulkClosureCount.value
        ? t('payroll.bulk_closure.open_count', { count: bulkClosureCount.value })
        : t('payroll.bulk_closure.open'),
    icon: 'archive',
    tier: bulkClosureCount.value || bulkClosureBlocked.value ? 'secondary' : 'overflow',
    variant: 'warning',
    show: canWriteEmployment.value,
    run: () => openWithBulkPeriod(() => {
      bulkClosurePeriod.value = bulkRunPeriod.value
      bulkClosureOpen.value = true
    }),
  },
  {
    key: 'statutory-bulk',
    label: t('payroll.people.statutory_bulk_action'),
    icon: 'clipboardCheck',
    tier: 'overflow',
    variant: 'warning',
    show: canCreatePerson.value,
    run: () => openWithBulkPeriod(() => { statutoryBulkOpen.value = true }),
  },
  {
    key: 'declaration-sign-bulk',
    label: t('payroll.people.declaration_sign_bulk_action'),
    icon: 'check',
    tier: 'overflow',
    variant: 'success',
    show: canCreatePerson.value,
    run: () => { declarationSignBulkOpen.value = true },
  },
  {
    key: 'taxpayer-declarations-zip',
    label: t('payroll.taxpayer_declaration.open_zip'),
    icon: 'download',
    tier: 'overflow',
    show: canReadSensitive.value,
    run: () => { taxpayerDeclarationsOpen.value = true },
  },
  {
    key: 'declaration-signature-dates',
    label: t('payroll.declaration_signature_dates.title'),
    icon: 'calendar',
    tier: 'secondary',
    variant: 'warning',
    show: canWritePerson.value && (
      (peopleFilter.value === 'tax_declaration_signed_on' && total.value > 0)
      || people.value.some(person => person.data_gaps?.some(gap => gap.key === 'tax_declaration_signed_on'))
    ),
    run: () => { declarationSignatureDatesOpen.value = true },
  },
  {
    key: 'health-insurer-bulk',
    label: t('payroll.health_insurer_bulk.open'),
    icon: 'clipboardCheck',
    tier: 'overflow',
    variant: 'warning',
    show: canQuickEditPerson.value,
    run: () => openWithBulkPeriod(() => { healthInsurerBulkOpen.value = true }),
  },
  {
    key: 'payout-defaults-bulk',
    label: t('payroll.people.payout_defaults_action'),
    icon: 'coin',
    tier: 'overflow',
    variant: 'warning',
    show: canWritePerson.value,
    run: () => {
      payoutDefaultsEmployeeIds.value = null
      payoutDefaultsOpen.value = true
    },
  },
  {
    key: 'workplace-bulk',
    label: t('payroll.people.workplace_bulk_action'),
    icon: 'pin',
    tier: 'overflow',
    variant: 'warning',
    show: canWriteEmployment.value,
    run: () => openWithBulkPeriod(() => { workplaceBulkOpen.value = true }),
  },
  {
    key: 'terms-bulk',
    label: t('payroll.people.terms_bulk_action'),
    icon: 'edit',
    tier: 'overflow',
    variant: 'warning',
    show: canWriteEmployment.value,
    run: () => openWithBulkPeriod(() => { termsBulkOpen.value = true }),
  },
])

const personActions = computed<ActionItem[]>(() => [
  {
    key: 'add-employment',
    label: t('payroll.people.add_employment'),
    icon: 'plus',
    tier: 'primary',
    variant: 'primary',
    show: auth.canWrite('payroll.employment.write') && expandedId.value !== null,
    run: () => { if (expandedId.value !== null) startCreate(expandedId.value) },
  },
  {
    // Nevratná akce patří do „…", ne mezi hlavní tlačítka.
    //
    // Když smazat nejde, akce se NESKRÝVÁ a ani nezešedne — důvod se řekne až
    // při pokusu. Trvalý banner nad kartou zabíral nejlepší místo stránky
    // vysvětlením něčeho, co uživatel zrovna nedělá.
    key: 'delete-person',
    label: t('payroll.people.delete.person_action'),
    icon: 'trash',
    tier: 'advanced',
    variant: 'danger',
    disabled: deletingPerson.value,
    show: canCreatePerson.value && selectedPerson.value !== null,
    run: () => {
      if (selectedPerson.value?.can_delete !== true) {
        toast.error(personDeleteBlocker.value?.message ?? t('payroll.people.delete.blocked_title'))
        return
      }
      void removePerson()
    },
  },
])

/**
 * Rychlé akce v řádku seznamu.
 *
 * Why: účetní, která chce zapsat nepřítomnost, musela otevřít kartu, najít v ní
 * rozcestník agend a teprve odtud kliknout dál — tři kliky na jeden zápis, a to
 * u agendy, kterou dělá denně. Katalog agend
 * ({@link file://./payrollAgendaLinks.ts}) je přitom hotový, takže se jen
 * znovupoužije: nejčastější trojice (docházka, nepřítomnosti, mzdové vstupy)
 * je v řádku jako ikona, zbytek pod „Další agendy". Katalog zůstává JEDINÝM
 * zdrojem popisků, ikon i práv — seznam ani karta si nic nedrží stranou.
 *
 * Seznam kvůli tomu NEDĚLÁ žádný dotaz navíc: cíle vztahových agend nese
 * `employment_refs`, který jede v témže poddotazu jako `employment_count`.
 */
const quickAgendas = computed<PayrollAgendaDefinition[]>(
  // Stabilní řazení: nejčastější dopředu, jinak pořadí katalogu. Bez toho by
  // trojice v řádku byla náhodná podle toho, kam kdo agendu do katalogu vložil.
  () => [...payrollAgendas].sort(
    (left, right) => Number(right.quick ?? false) - Number(left.quick ?? false),
  ),
)

/**
 * Vztahy, do kterých má smysl něco zadávat. Archivovaný ani nenastoupivší vztah
 * není cíl — nabízet ho by znamenalo poslat účetní zadat docházku někam, kde ji
 * agenda stejně odmítne. Když osobě zbydou jen takové, nabídnou se přesto: lepší
 * je otevřít agendu, která řekne proč, než tvrdit, že vztah není žádný.
 */
const AGENDA_TARGET_STATUSES: readonly PayrollEmploymentStatus[] = [
  'planned',
  'preregistered',
  'active',
  'suspended',
  'ended',
]

function agendaEmployments(person: PayrollPersonListItem): PayrollPersonEmploymentRef[] {
  const refs = person.employment_refs ?? []
  const usable = refs.filter(item => AGENDA_TARGET_STATUSES.includes(item.status))
  return usable.length > 0 ? usable : refs
}

/*
 * Osoba s víc pracovními vztahy se musí zeptat, do kterého zápis patří — ale
 * jen ona. U jednoho vztahu (drtivá většina lidí) zůstává akce OBYČEJNÝM
 * odkazem, takže nestojí klik navíc a jde otevřít i na nové kartě prohlížeče.
 * Dialog se proto vrací jen tam, kde `to` chybí.
 */
function agendaTarget(person: PayrollPersonListItem, agenda: PayrollAgendaDefinition) {
  if (agenda.scope === 'person') return agenda.to(0, person.id)
  const targets = agendaEmployments(person)
  return targets.length === 1 ? agenda.to(targets[0]!.id, person.id) : null
}

const agendaPicker = ref<{ person: PayrollPersonListItem; agenda: PayrollAgendaDefinition } | null>(null)
const agendaPickerEmployments = computed(
  () => (agendaPicker.value === null ? [] : agendaEmployments(agendaPicker.value.person)),
)

function employmentStatusLabel(status: PayrollEmploymentStatus): string {
  return t(`payroll.people.employment_status.${status}`)
}

function employmentPickerLabel(employment: PayrollPersonEmploymentRef): string {
  const parts = [relationLabel(employment.relation_type)]
  const personalNumber = personalNumberLabel(t, employment.code)
  if (personalNumber !== '') parts.push(personalNumber)
  parts.push(employmentStatusLabel(employment.status))
  return parts.join(' · ')
}

function chooseAgendaEmployment(employment: PayrollPersonEmploymentRef) {
  const picked = agendaPicker.value
  if (!picked) return
  agendaPicker.value = null
  void router.push(picked.agenda.to(employment.id, picked.person.id))
}

function quickActions(person: PayrollPersonListItem): RowAction[] {
  return quickAgendas.value.map((agenda) => {
    const allowed = auth.canRead(agenda.permission)
    const targets = agendaEmployments(person)
    const missingEmployment = agenda.scope === 'employment' && targets.length === 0
    const blocked = !allowed || missingEmployment
    const to = blocked ? undefined : agendaTarget(person, agenda) ?? undefined
    return {
      key: `agenda-${agenda.key}`,
      label: t(payrollAgendaLabelKey(agenda.key)),
      icon: agenda.icon,
      variant: agenda.variant,
      /*
       * Blokovaná akce se NESKRÝVÁ — mizející tlačítko nejde odlišit od tlačítka,
       * které tam nikdy nebylo, a uživatel pak hledá funkci, o které ví, že
       * existuje. Zůstane zašedlá i s větou proč; `RowActionsMenu` ji vypíše
       * viditelně, protože `title` na dotykovém displeji nic neřekne.
       */
      disabled: blocked,
      disabledReason: !allowed
        ? t('payroll.people.quick_actions.no_permission')
        : (missingEmployment ? t('payroll.people.quick_actions.no_employment') : undefined),
      to,
      run: blocked || to !== undefined
        ? undefined
        : () => { agendaPicker.value = { person, agenda } },
    } satisfies RowAction
  })
}

function removeEmploymentFromDetail(personId: number, employmentId: number) {
  const detail = details.value[personId]
  if (detail) {
    detail.employments = detail.employments.filter(item => item.id !== employmentId)
  }
  const listItem = people.value.find(item => item.id === personId)
  if (listItem && listItem.employment_count > 0) listItem.employment_count -= 1
}

/*
 * Sloučení přesunulo data do jiného vztahu a sloučený smazalo. Karta osoby se
 * načte celá znovu: změnil se cílový vztah (druh, nástup, časová osa) i souhrny
 * osoby, které z vztahů vycházejí.
 */
async function reloadAfterMerge(personId: number, employmentId: number, target: PayrollEmployment) {
  removeEmploymentFromDetail(personId, employmentId)
  updateEmployment(personId, target)
  try {
    details.value[personId] = await payrollApi.person(personId)
  } catch {
    // Karta zůstane s místně upraveným stavem; další otevření ji načte znovu.
  }
}

function resetEmployeeForm(
  next?: Pick<PayrollPersonCreatePayload, 'relation_type' | 'planned_start_on' | 'office_id'>,
  template: PayrollAgreementTemplate | null = null,
) {
  employeeForm.first_name = ''
  employeeForm.last_name = ''
  employeeForm.birth_surname = ''
  birthSurnameFollowsLastName.value = true
  employeeForm.birth_date = ''
  derivedBirthDate.value = ''
  employeeForm.birth_number = ''
  employeeForm.relation_type = next?.relation_type ?? 'employment'
  employeeForm.planned_start_on = next?.planned_start_on ?? todayIso()
  employeeForm.fixed_term_end_on = ''
  employeeForm.employment_code = ''
  employeeForm.monthly_gross = null
  appliedEmployeeTemplate.value = template
  employeeAgreement.value = template !== null
    ? employeeAgreementFromTemplate(template)
    : isAgreementRelation(employeeForm.relation_type) ? emptyEmployeeAgreement() : null
  employeeForm.weekly_hours = '40.00'
  employeeForm.office_id = next?.office_id ?? null
  employeeForm.health_insurer_code = ''
  employeeForm.jmhz_apz_contribution_status = 'no'
  employeeForm.jmhz_apz_instrument_code = null
  employeeForm.jmhz_functional_benefits_status = 'no'
  employeeForm.jmhz_temporary_assignment_status = 'no'
  employeeError.value = ''
}

function prefillEmployeeForm(includeOffice: boolean) {
  void loadPayrollOnboardingDefaults().then((defaults) => {
    if (!showEmployeeForm.value) return
    offices.value = defaults.offices
    if (includeOffice) {
      employeeForm.office_id ??= defaults.default_office_id ?? (defaults.offices.length === 1 ? defaults.offices[0].id : null)
    }
    if (employeeForm.health_insurer_code === '') {
      employeeForm.health_insurer_code = defaults.default_health_insurer_code ?? ''
    }
  })
}

function openEmployeeForm() {
  if (!canCreatePerson.value) return
  resetEmployeeForm()
  createdEmployeeId.value = null
  showEmployeeForm.value = true
  prefillEmployeeForm(true)
}

function closeEmployeeForm() {
  showEmployeeForm.value = false
  employeeError.value = ''
}

function relationLabel(type: PayrollRelationType): string {
  return t(`payroll.people.relations.${type}`)
}

function statusLabel(isActive: boolean): string {
  return t(isActive ? 'payroll.people.status.active' : 'payroll.people.status.inactive')
}

/**
 * Dva lidé se stejným jménem se v seznamu nedali rozlišit. Rozlišovač je osobní
 * číslo pracovního vztahu (`code`) — je jednoznačné, není citlivé a seznam ho
 * už vrací, takže nestojí ani řádek navíc v dotazu.
 *
 * Rodné číslo tu SCHVÁLNĚ není: seznam ho nevrací, doplnit by ho šlo jen
 * maskované (`value_masked`) a maska je po zúžení na dvě číslice (`••••••••89`)
 * jako rozlišovač stejně slabá — za cenu citlivého údaje na první obrazovce.
 *
 * U víc vztahů se vypíšou dva kódy a zbytek se shrne číslem, aby řádek
 * nenarostl; `+2` je bez gramatiky, proto nepotřebuje překlad.
 */
function personCodeLabel(person: PayrollPersonListItem): string {
  const codes = [...person.employment_refs]
    .sort((a, b) => Number(b.is_primary) - Number(a.is_primary))
    .map(item => employmentCodeLabel(item.code))
    .filter(code => code !== '')
  if (codes.length === 0) return ''
  const shown = codes.slice(0, 2).join(', ')
  const rest = codes.length - 2
  return t('payroll.common.personal_number_short', { code: rest > 0 ? `${shown} +${rest}` : shown })
}

/**
 * Karta osoby má adresu (`?person=<id>`), takže řádek seznamu na ni míří
 * OPRAVDOVÝM odkazem — ne divem s posluchačem. Jen tak funguje prostřední klik,
 * Ctrl+klik i klávesnice.
 */
function personLink(person: PayrollPersonListItem) {
  return { query: { ...route.query, person: String(person.id) } }
}

/**
 * Jeden další krok místo obecného „Chybí".
 *
 * Pořadí NEURČUJE prohlížeč: server posílá mezery už seřazené podle skutečného
 * pracovního postupu (katalog `PayrollPersonDataGapCatalog`). Druhý seznam
 * priorit tady by se s ním dřív nebo později rozešel a dvě obrazovky by
 * doporučovaly začít něčím jiným.
 *
 * Blokující mezery mají přednost před radami — „doplňte kontakt" nemá stát
 * nad „bez rodného čísla neprojde podání".
 */
function personGaps(person: PayrollPersonListItem): PayrollPersonDataGap[] {
  return person.data_gaps ?? []
}

function personNextGap(person: PayrollPersonListItem): PayrollPersonDataGap | null {
  const gaps = personGaps(person)

  return gaps.find(gap => gap.severity === 'blocking') ?? gaps[0] ?? null
}

function personNextStep(person: PayrollPersonListItem): string {
  return personNextGap(person)?.key ?? 'ready'
}

function nextStepLabel(person: PayrollPersonListItem): string {
  return t(`payroll.people.next_step.${personNextStep(person)}`)
}

function nextStepActionLabel(person: PayrollPersonListItem): string {
  return t(`payroll.people.next_step.action.${personNextStep(person)}`)
}

async function load(silent = false) {
  if (!silent) loading.value = true
  loadFailed.value = false
  try {
    const page = await payrollApi.peoplePage({
      limit: pageSize,
      offset: offset.value,
      filter: peopleFilter.value,
      q: searchQuery.value.trim(),
      sort_key: activeSort.value?.key,
      sort_dir: activeSort.value?.dir,
      include_contacts: contactsShown.value || undefined,
      ...(peopleFilter.value === 'run_finding' && runFinding !== null ? runFinding : {}),
      ...(peopleFilter.value === 'tax_declaration_signed_on' && declarationSignaturePeriod.value
        ? { period: declarationSignaturePeriod.value }
        : {}),
    })
    people.value = page.items
    total.value = page.total
    if (page.total > 0 || !narrowed.value) {
      hasAnyPeople.value = page.total > 0
    } else {
      // Prázdno po zúžení znamená obojí. Rozhodne JEDEN doplňkový dotaz na
      // nezúžený počet — a jen v tomhle vzácném případě.
      hasAnyPeople.value = (await payrollApi.peoplePage({
        limit: 1,
        offset: 0,
        filter: 'all',
      })).total > 0
    }
    pruneDetails()
  } catch {
    // `people` se schválně nevynuluje — poslední známý seznam je pořád lepší
    // informace než prázdno, které by vypadalo jako „firma nemá zaměstnance".
    loadFailed.value = true
    if (silent) throw new Error(t('payroll.people.load_failed'))
    toast.error(t('payroll.people.load_failed'))
  } finally {
    if (!silent) loading.value = false
  }
}

/*
 * Detail se drží jen k řádkům, které jsou na stránce, plus k právě otevřené
 * osobě. Jinak by po přestránkování zůstal v paměti někdo, koho seznam už
 * nezobrazuje, a rozbalený řádek by ukazoval mimo obrazovku.
 */
function pruneDetails() {
  const visible = new Set(people.value.map(item => item.id))
  for (const key of Object.keys(details.value)) {
    const id = Number(key)
    if (!visible.has(id) && id !== expandedId.value) delete details.value[id]
  }
}

/*
 * Jiné zúžení = jiná množina osob; zůstat na třetí stránce by ukázalo prázdno.
 * Rozbalený řádek se přitom zavírá — patřil předchozímu výběru a nad novým
 * seznamem by visel jako řádek, který v něm nejde najít.
 */
function reloadFromFirstPage() {
  offset.value = 0
  backToList()
  void load()
}

// Stránkuje sdílená `PaginationBar` (číslo stránky od jedné); server zná offset.
function goToPage(nextPage: number) {
  offset.value = Math.max(0, (nextPage - 1) * pageSize)
  backToList()
  void load()
}

/*
 * Filtr a hledání teď stojí požadavek, takže se hledání nesmí posílat na každé
 * písmeno. Vlastní `setTimeout` proto, že sdílený pomocník v projektu není —
 * stejný vzor používá i seznam bankovních výpisů.
 */
const SEARCH_DEBOUNCE_MS = 300
let searchTimer: ReturnType<typeof setTimeout> | undefined
// Když zúžení přestaví kód (po založení osoby), načte si stránku sám; hlídač se
// odmlčí, aby nenačítal podruhé a nezavřel právě otevřenou osobu.
let suppressNarrowingReload = false

watch(peopleFilter, () => {
  if (suppressNarrowingReload) return
  reloadFromFirstPage()
})

watch(searchQuery, () => {
  if (searchTimer !== undefined) clearTimeout(searchTimer)
  if (suppressNarrowingReload) return
  searchTimer = setTimeout(reloadFromFirstPage, SEARCH_DEBOUNCE_MS)
})

async function toggleDetail(person: PayrollPersonListItem) {
  if (!confirmDiscardCardChanges()) return
  if (expandedId.value === person.id) {
    expandedId.value = null
    advancedProfileOpen.value = false
    return
  }

  expandedId.value = person.id
  advancedProfileOpen.value = false
  if (details.value[person.id]) return

  loadingDetailId.value = person.id
  try {
    details.value[person.id] = await payrollApi.person(person.id)
  } catch {
    expandedId.value = null
    toast.error(t('payroll.people.detail_load_failed'))
  } finally {
    loadingDetailId.value = null
  }
}

function startCreate(personId: number) {
  const start = todayIso()
  creatingForId.value = personId
  newEmploymentMonthlyGross.value = null
  newEmploymentHourlyRate.value = ''
  newEmploymentError.value = ''
  newEmploymentInvalidField.value = null
  newEmploymentOpenAgreements.value = []
  newEmploymentBeforeTemplate.value = null
  newEmploymentPrefilledBasis = null
  newEmployment.value = employmentDraft(
    '',
    'employment',
    start,
    null,
    // Stejně jako server (hasOverlappingPrimary): primární vztah skončený před
    // nástupem nového hlavní roli neblokuje.
    details.value[personId]?.employments.every(item => !item.is_primary
      || (item.end_date !== null && item.end_date < start)) ?? true,
  )
  const draft = newEmployment.value
  void loadPayrollOnboardingDefaults().then((defaults) => {
    if (newEmployment.value !== draft) return
    offices.value = defaults.offices
    draft.terms.office_id ??= defaults.default_office_id ?? (defaults.offices.length === 1 ? defaults.offices[0].id : null)
  })
}

function employmentDraft(
  code: string,
  relationType: PayrollRelationType,
  start: string,
  monthlyGrossMinor: number | null,
  isPrimary: boolean,
): PayrollEmploymentCreatePayload {
  return {
    code,
    relation_type: relationType,
    meal_entitlement_basis: 'shift',
    monthly_gross_minor: monthlyGrossMinor,
    terms: {
      remuneration_type: null,
      remuneration_basis_kind: null,
      hourly_rate_minor: null,
      remuneration_basis: null,
      office_id: null,
      effective_from: start,
      contract_signed_on: null,
      planned_start_on: start,
      actual_start_on: null,
      fixed_term_end_on: null,
      weekly_hours: isAgreementRelation(relationType) ? null : '40.00',
      work_place: null,
      regular_workplace: null,
      jmhz_workplace_municipality_code: null,
      jmhz_workplace_country_code: null,
      // Předvybrané „ne" — na otázky se formulář ptá rovnou, viz
      // JmhzRelationQuestions.vue.
      jmhz_apz_contribution_status: 'no',
      jmhz_apz_instrument_code: null,
      jmhz_functional_benefits_status: 'no',
      jmhz_temporary_assignment_status: 'no',
      cz_isco_code: null,
      activity_code: null,
      jmhz_relationship_detail_code: null,
      social_insurance_participation: 'automatic',
      health_insurance_participation: 'automatic',
      tax_regime: 'advance',
      foreign_legislation_country_code: null,
      a1_certificate_until: null,
      risky_work: false,
      tax_declaration_signed: false,
      is_primary: isPrimary,
      change_reason: t('payroll.people.initial_terms'),
    },
  }
}

function applyNewEmploymentAgreement(template: PayrollAgreementTemplate) {
  const draft = newEmployment.value
  if (!draft || draft.relation_type !== template.relation_type || savingNew.value) return
  const terms = draft.terms
  newEmploymentBeforeTemplate.value ??= {
    terms: {
      remuneration_type: terms.remuneration_type,
      remuneration_basis_kind: terms.remuneration_basis_kind,
      remuneration_basis: terms.remuneration_basis,
      weekly_hours: terms.weekly_hours,
      work_place: terms.work_place,
      regular_workplace: terms.regular_workplace,
    },
    monthlyGross: newEmploymentMonthlyGross.value,
    hourlyRate: newEmploymentHourlyRate.value,
  }
  const hourly = template.remuneration_type === 'hourly'
  terms.remuneration_type = template.remuneration_type
  terms.remuneration_basis_kind = hourly ? 'agreement' : null
  terms.remuneration_basis = null
  newEmploymentMonthlyGross.value = template.monthly_gross_minor === null ? null : template.monthly_gross_minor / 100
  newEmploymentHourlyRate.value = hourly ? templateAmount(template) : ''
  terms.weekly_hours = template.weekly_hours ?? newEmploymentBeforeTemplate.value.terms.weekly_hours
  terms.work_place = template.work_place ?? newEmploymentBeforeTemplate.value.terms.work_place
  terms.regular_workplace = template.regular_workplace ?? newEmploymentBeforeTemplate.value.terms.regular_workplace
}

/** Odpověď 409 na další DPP vedle otevřené dohody, viz PayrollOpenAgreements na serveru. */
function openAgreementsFromError(error: unknown): PayrollOpenAgreement[] | null {
  const response = (error as { response?: { status?: number; data?: { error?: { code?: string; open_agreements?: PayrollOpenAgreement[] } } } }).response
  if (response?.status !== 409 || response.data?.error?.code !== 'open_agreement_exists') return null
  return response.data.error.open_agreements ?? []
}

async function saveNew(personId: number, choice: { use_open_agreement?: number; confirm_new_agreement?: boolean } = {}) {
  if (!newEmployment.value || savingNew.value) return
  const hourly = newEmployment.value.terms.remuneration_type === 'hourly'
  const hourlyRate = parsePayrollAmountToMinor(newEmploymentHourlyRate.value)
  const monthlyGross = newEmploymentMonthlyGross.value
  const hasMonthlyGross = typeof monthlyGross === 'number' && monthlyGross >= 0
  if (hourly && (hourlyRate === null || hourlyRate <= 0 || hourlyRate > 1_000_000_000)) {
    rejectNewEmploymentField('hourly_rate_minor', t('payroll.people.remuneration.hourly_invalid'))
    return
  }
  if (hourly && !(newEmployment.value.terms.remuneration_basis ?? '').trim()) {
    rejectNewEmploymentField('remuneration_basis', t('payroll.people.remuneration.basis_required'))
    return
  }
  if (hourly && !newEmployment.value.terms.remuneration_basis_kind) {
    rejectNewEmploymentField('remuneration_basis_kind', t('payroll.people.remuneration.basis_kind_required'))
    return
  }
  savingNew.value = true
  newEmploymentError.value = ''
  newEmploymentInvalidField.value = null
  try {
    const { employment, warnings, reused, extended_to: extendedTo } = await payrollApi.createEmployment(personId, {
      ...newEmployment.value,
      ...choice,
      monthly_gross_minor: !hourly && hasMonthlyGross
        ? Math.round(monthlyGross * 100)
        : null,
      terms: {
        ...newEmployment.value.terms,
        effective_from: newEmployment.value.terms.planned_start_on,
        fixed_term_end_on: newEmployment.value.terms.fixed_term_end_on || null,
        weekly_hours: newEmployment.value.terms.weekly_hours?.trim().replace(',', '.') || null,
        hourly_rate_minor: hourly ? hourlyRate : null,
        remuneration_basis_kind: hourly ? newEmployment.value.terms.remuneration_basis_kind : null,
        remuneration_basis: hourly ? (newEmployment.value.terms.remuneration_basis ?? '').trim() || null : null,
      },
    })
    newEmploymentOpenAgreements.value = []
    if (reused) {
      updateEmployment(personId, employment)
      creatingForId.value = null
      newEmployment.value = null
      toast.success(extendedTo
        ? t('payroll.people.open_agreement.reused_extended', { code: employment.code, date: formatDate(extendedTo) })
        : t('payroll.people.open_agreement.reused', { code: employment.code }))
      return
    }
    const person = details.value[personId]
    if (person) person.employments.push(employment)
    const listItem = people.value.find(item => item.id === personId)
    if (listItem) {
      listItem.employment_count += 1
      if (!listItem.relation_types.includes(employment.relation_type)) {
        listItem.relation_types.push(employment.relation_type)
      }
      // Vztah zaplnil právě jednu mezeru; ostatní zná jen server.
      listItem.setup_gaps = listItem.setup_gaps.filter(gap => gap !== 'employment')
      listItem.needs_setup = listItem.setup_gaps.length > 0
    }
    /*
     * Vztahem naopak některé povinnosti VZNIKAJÍ (pojišťovna, daňová rezidence,
     * prohlášení) — katalog je u osoby bez vztahu záměrně mlčí. Přepočítat to
     * v prohlížeči nejde, tak si to řekne server.
     */
    void refreshDataGaps(personId)
    creatingForId.value = null
    newEmployment.value = null
    if (warnings.length > 0) {
      toast.warning(t('payroll.people.employment_created_with_warnings', { messages: warnings.map(warning => warning.message).join(' ') }))
    } else {
      toast.success(t('payroll.people.employment_created'))
    }
    warnLockedRunGaps([employment])
  } catch (error) {
    const openAgreements = openAgreementsFromError(error)
    if (openAgreements !== null) {
      newEmploymentOpenAgreements.value = openAgreements
      return
    }
    newEmploymentError.value = apiErrorMessage(error, t('payroll.people.mutation_failed'))
    const field = apiErrorField(error)
    if (field !== null && NEW_EMPLOYMENT_FIELD_TARGETS[field]) {
      rejectNewEmploymentField(field, newEmploymentError.value)
    }
    toast.error(newEmploymentError.value)
  } finally {
    savingNew.value = false
  }
}

function firstEmploymentStart(personId: number): string | null {
  return (details.value[personId]?.employments ?? [])
    .map(item => item.actual_start_date ?? item.start_date)
    .filter((date): date is string => date !== null)
    .sort()[0] ?? null
}

function updateEmployment(personId: number, updated: PayrollEmployment) {
  const employments = details.value[personId]?.employments
  if (!employments) return
  const index = employments.findIndex(item => item.id === updated.id)
  if (index >= 0) employments[index] = updated
}

async function createEmployee(event: SubmitEvent) {
  if (savingEmployee.value) return
  const firstName = employeeForm.first_name.trim()
  const lastName = employeeForm.last_name.trim()
  /*
   * Obě části jsou povinné, ne jen dohromady: historická identita je hlásí
   * ZVLÁŠŤ a osoba bez nich neprojde měsíčním JMHZ.
   */
  if (!firstName || !lastName) {
    employeeError.value = t('payroll.people.create.name_required')
    toast.error(employeeError.value)
    return
  }
  if (newEmployeeCodeInvalid.value) {
    toast.error(t('payroll.common.personal_number_invalid'))
    return
  }
  const agreement = employeeAgreement.value
  const template = appliedEmployeeTemplate.value
  const remunerationType = agreement?.remunerationType ?? null
  const agreementAmount = agreement === null ? null : parsePayrollAmountToMinor(agreement.amount)
  const hourlyAgreement = remunerationType === 'hourly'
  if (remunerationType !== null && (agreementAmount === null || agreementAmount < 0 || agreementAmount > 1_000_000_000 || (hourlyAgreement && agreementAmount === 0))) {
    employeeError.value = t(hourlyAgreement ? 'payroll.people.remuneration.hourly_invalid' : 'payroll.agreement_templates.amount_invalid')
    return
  }
  if (hourlyAgreement && !agreement?.basis.trim()) {
    employeeError.value = t('payroll.people.remuneration.basis_required')
    return
  }
  savingEmployee.value = true
  employeeError.value = ''
  const payload: PayrollPersonCreatePayload = {
    full_name: newEmployeeFullName.value,
    first_name: firstName,
    last_name: lastName,
    birth_surname: employeeForm.birth_surname.trim() || null,
    birth_date: employeeForm.birth_date || null,
    birth_number: employeeForm.birth_number.trim() || null,
    relation_type: employeeForm.relation_type,
    planned_start_on: employeeForm.planned_start_on,
    ...(employeeForm.fixed_term_end_on ? { fixed_term_end_on: employeeForm.fixed_term_end_on } : {}),
    employment_code: employeeForm.employment_code.trim() || null,
    monthly_gross: agreement === null && typeof employeeForm.monthly_gross === 'number'
      ? employeeForm.monthly_gross
      : null,
    office_id: employeeForm.office_id,
    weekly_hours: (agreement?.weeklyHours ?? employeeForm.weekly_hours).trim().replace(',', '.') || null,
    ...(agreement === null ? {} : {
      ...(remunerationType === null ? {} : {
        remuneration_type: remunerationType,
        monthly_gross_minor: hourlyAgreement ? null : agreementAmount,
        hourly_rate_minor: hourlyAgreement ? agreementAmount : null,
        ...(hourlyAgreement ? { remuneration_basis_kind: 'agreement', remuneration_basis: agreement.basis.trim() } as const : {}),
      }),
      work_place: agreement.workPlace.trim() || null,
      regular_workplace: agreement.regularWorkplace.trim() || null,
    }),
    /*
     * Pojišťovna je zákonná evidence osoby, ne sloupec karty — zapisuje ji ale
     * TENTÝŽ požadavek, a to v jedné transakci se zaměstnancem. Druhé volání by
     * po svém selhání nechalo osobu bez zákonem vyžadované evidence.
     */
    health_insurer_code: employeeForm.health_insurer_code.trim() || null,
    jmhz_apz_contribution_status: employeeForm.jmhz_apz_contribution_status,
    jmhz_apz_instrument_code: employeeForm.jmhz_apz_instrument_code,
    jmhz_functional_benefits_status: employeeForm.jmhz_functional_benefits_status,
    jmhz_temporary_assignment_status: employeeForm.jmhz_temporary_assignment_status,
  }
  try {
    const created = await payrollApi.createPerson(payload)
    const addNext = event.submitter?.getAttribute('value') === 'next' && showEmployeeForm.value
    if (addNext) {
      resetEmployeeForm(payload, template)
      prefillEmployeeForm(false)
    } else {
      showEmployeeForm.value = false
    }
    // Nová osoba musí být vidět bez ohledu na to, co bylo v hledání a filtru —
    // zúžení se proto srovná JEŠTĚ před načtením, ne po něm.
    suppressNarrowingReload = true
    peopleFilter.value = 'all'
    searchQuery.value = ''
    offset.value = 0
    await nextTick()
    suppressNarrowingReload = false
    if (addNext) employeeFirstName.value?.focus()
    await load()
    details.value[created.id] = created
    if (!addNext) {
      createdEmployeeId.value = created.id
      expandedId.value = created.id
    }
    toast.success(t('payroll.people.create.created'))
    warnLockedRunGaps(created.employments)
  } catch (error) {
    employeeError.value = apiErrorMessage(
      error,
      t('payroll.people.create.failed'),
    )
    toast.error(employeeError.value)
  } finally {
    savingEmployee.value = false
  }
}

/**
 * Nástup nového vztahu spadá do měsíce, který už má schválený běh: řekne se to
 * hned při založení, ne až když někdo zjistí, že osobě chybí mzda. Trvalé
 * upozornění s odkazem na běh drží karta vztahu.
 */
function warnLockedRunGaps(employments: PayrollEmployment[]) {
  const periods = [...new Set(employments.flatMap(item => (item.locked_run_gaps ?? []).map(gap => gap.period)))].sort()
  if (periods.length === 0) return
  toast.warning(t('payroll.people.locked_run_gap.toast', { periods: periods.map(period => formatPeriod(period)).join(', ') }, periods.length))
}

/**
 * Optimistické přepočítání mezer po uložení profilu. Autoritou zůstává server
 * (`setup_gaps` v seznamu) — tohle jen srovná štítek hned po uložení, aby po
 * doplnění adresy nesvítil dál až do dalšího načtení seznamu.
 *
 * Mezera `employment` se tu nepočítá: profil o pracovních vztazích nic neví,
 * takže se přebírá z dosavadní hodnoty.
 */
function profileSetupGaps(
  updated: PayrollPersonProfile,
  previous: PayrollPersonSetupGap[],
): PayrollPersonSetupGap[] {
  const today = todayIso()
  const effective = (from: string, to: string | null): boolean =>
    from <= today && (to === null || to >= today)

  const gaps: PayrollPersonSetupGap[] = []
  if (!updated.identity_history.some(row =>
    (row.first_name ?? '') !== '' && (row.last_name ?? '') !== ''
    && effective(row.effective_from, row.effective_to),
  )) gaps.push('name')
  if (!updated.addresses.some(row =>
    row.address_type === 'residence' && effective(row.effective_from, row.effective_to),
  )) gaps.push('residence')
  if (!updated.contacts.some(row => row.is_active && row.is_primary)) gaps.push('contact')
  if (!updated.identifiers.some(row =>
    ['birth_number', 'ecp', 'vcp'].includes(row.identifier_type),
  )) gaps.push('identifier')
  if (previous.includes('employment')) gaps.push('employment')

  return gaps
}

const personDataVersion = ref(0)

function updatePersonProfile(updated: PayrollPersonProfile) {
  const person = people.value.find(item => item.id === updated.employee_id)
  const detail = details.value[updated.employee_id]
  const gaps = profileSetupGaps(updated, person?.setup_gaps ?? detail?.setup_gaps ?? [])
  if (person) {
    person.full_name = updated.full_name
    person.profile_status = updated.profile_status
    person.setup_gaps = gaps
    person.needs_setup = gaps.length > 0
  }
  if (detail) {
    detail.full_name = updated.full_name
    detail.profile_status = updated.profile_status
    detail.setup_gaps = gaps
    detail.needs_setup = gaps.length > 0
  }
  void refreshDataGaps(updated.employee_id)
}

/**
 * Doplněný údaj musí zhasnout značku — ale rozhodnout o tom smí jen SERVER.
 *
 * Katalog mezer sahá i tam, kam osobní karta nevidí (zákonná evidence, ověření
 * výplatního účtu, pracovní vztahy), takže dopočítat ho v prohlížeči by
 * znamenalo opsat si pravidla podruhé — a ta kopie by se rozešla. Místo toho se
 * po uložení dotáhne osoba znovu; je to jeden levný požadavek a odpověď je
 * autoritativní.
 *
 * Selhání se schválně přechází mlčky: údaj je uložený, jen štítek počká na
 * další načtení seznamu. Chybová hláška by tvrdila, že se něco nepovedlo.
 */
async function refreshDataGaps(personId: number) {
  // UI-26: kmenová data osoby se změnila, registrační profil A1 u vztahů se
  // má načíst znovu (občanství, rodné příjmení).
  personDataVersion.value++
  let fresh: PayrollPerson
  try {
    fresh = await payrollApi.person(personId)
  } catch {
    return
  }
  for (const target of [
    people.value.find(item => item.id === personId),
    details.value[personId],
  ]) {
    if (!target) continue
    target.data_gaps = fresh.data_gaps
    target.data_gap_counts = fresh.data_gap_counts
    target.setup_gaps = fresh.setup_gaps
    target.needs_setup = fresh.needs_setup
  }
  // Prohlášení k dani i povinnosti vztahu se odvozují ze zákonné evidence osoby.
  // Přebírají se jen tyhle údaje, aby se nepřepsal rozepsaný formulář vztahu.
  for (const employment of details.value[personId]?.employments ?? []) {
    const updated = fresh.employments?.find(item => item.id === employment.id)
    if (!updated) continue
    employment.tax_declaration = updated.tax_declaration
    employment.checklist = updated.checklist
  }
}

async function refreshPeopleAndStatutoryEvidence(silent = false) {
  const currentPerson = expandedId.value
  await Promise.all([
    load(silent),
    currentPerson === null ? Promise.resolve() : refreshDataGaps(currentPerson),
    statutoryPanel.value?.reloadIfPristine(),
  ])
}

function updateQuickEdit(result: PayrollPersonQuickEditResponse) {
  updatePersonProfile(result.profile)
  if (result.employment) {
    updateEmployment(result.profile.employee_id, result.employment)
  }
}

function toggleAdvancedProfile(event: Event) {
  const element = event.currentTarget as HTMLDetailsElement
  // Sbalení panel odmontuje; rozepsaná osobní evidence by tím zmizela.
  if (!element.open && cardSave.isDirty('advanced_profile')
    && !window.confirm(t('payroll.people.card_save.collapse_confirm'))) {
    element.open = true
    return
  }
  advancedProfileOpen.value = element.open
}

/**
 * Deep-link na člověka (`/payroll/people?person=12`) — z karty zaměstnance
 * na přehledu mezd. Bez toho vede „karta zaměstnance" jen na seznam a uživatel
 * v něm musí jméno znovu najít.
 *
 * Osoba nemusí být na načtené stránce — může být neaktivní, nebo až na páté.
 * Detail se proto dotahuje PŘÍMO podle id; prolistovat kvůli jednomu odkazu
 * celý seznam by stálo tolik požadavků, kolik má firma stránek. Neznámé ani
 * cizí id nic neotevře.
 */
async function openFromQuery() {
  const employmentRaw = Array.isArray(route.query.employment)
    ? route.query.employment[0]
    : route.query.employment
  let raw = Array.isArray(route.query.person) ? route.query.person[0] : route.query.person
  if ((typeof raw !== 'string' || raw === '')
    && typeof employmentRaw === 'string' && employmentRaw !== ''
  ) {
    const employmentId = Number(employmentRaw)
    if (!Number.isInteger(employmentId) || employmentId <= 0) return
    try {
      const summary = await payrollApi.employmentAgendaSummary(employmentId)
      raw = String(summary.employee_id)
    } catch {
      return
    }
  }
  if (typeof raw !== 'string' || raw === '') return
  const id = Number(raw)
  if (!Number.isInteger(id) || id <= 0) return
  const person = people.value.find(item => item.id === id)
  if (person) {
    await toggleDetail(person)
    return
  }

  loadingDetailId.value = id
  try {
    details.value[id] = await payrollApi.person(id)
    advancedProfileOpen.value = false
    expandedId.value = id
  } catch {
    // Odkaz na neznámou osobu je slepý, ne rozbitý — seznam zůstane, jak byl.
  } finally {
    loadingDetailId.value = null
  }
}

/**
 * Zákonná evidence a vyživované osoby nejsou stránka, ale panel karty osoby —
 * ze seznamu k nim proto vede `?person=<id>&panel=<klíč>`. Bez tohohle by
 * rychlá akce doručila člověka na kartu a on by panel hledal očima; u
 * vyživovaných osob dokonce pod sbaleným „Další údaje", takže by ho nenašel.
 *
 * Parametr se po použití z adresy odstraní: je to jednorázový povel, ne stav
 * obrazovky, a při návratu Zpět by panel bez varování odscrolloval znovu.
 *
 * Úklid adresy musí proběhnout PŘED odscrollováním. `router.replace` je
 * plnohodnotná navigace, takže na ni sáhne `scrollBehavior` routeru — a ten by
 * scroll na panel vzápětí zase smázl skokem na začátek stránky. Proto ho
 * `scrollBehavior` u odebrání povelu `?panel=` vynechává (viz router).
 */
const employmentCards = ref<InstanceType<typeof EmploymentCard>[]>([])

const EMPLOYMENT_PANEL_SECTIONS = [
  'jmhz_profile',
  'employment_terms',
  'employment_checklist',
  // Registrace vztahu u ČSSZ (profil A1, dohlášení A3) — na kartě vztahu.
  'registration',
  /*
   * Identifikátory přidělené ČSSZ (OIČ / IK MPSV, ID PPV) NEleží na kartě
   * osoby, ale na kartě pracovního vztahu (`EmploymentJmhzIdentityPanel`).
   * Doskok se trefí, jen když je karta vztahu na stránce; sbalený `<details>`
   * si `revealField()` otevře sám.
   */
  'jmhz_identity',
  // Odložený příjem po skončení vztahu, taky na kartě pracovního vztahu.
  'deferred_income',
  // Karta Skončení vztahu (srážky z odstupného podle § 299 odst. 4 o. s. ř.).
  'termination',
  'exit_documents',
  // Počáteční roční úhrny, na kartě hlavního (bez něj posledního) pracovního vztahu.
  'opening_balances',
] as const

/** Sekce, které umí otevřít `PayrollPersonProfilePanel.focusSection()`. */
const PROFILE_PANEL_SECTIONS = [
  'registration_identity',
  'addresses',
  'contacts',
  'identifiers',
  'accounts',
] as const

const FOCUSABLE_PANELS = [
  ...EMPLOYMENT_PANEL_SECTIONS,
  ...PROFILE_PANEL_SECTIONS,
  'statutory_evidence',
  'dependants',
  'foreign_permit',
  'taxable_income_requests',
  'pension_requests',
] as const

type ProfilePanelSection = typeof PROFILE_PANEL_SECTIONS[number]

/** Odkaz `?employment=<id>` bez `panel=`: karta osoby začíná souhrnem, vztah leží až pod ním. */
async function focusEmployment() {
  const raw = Array.isArray(route.query.employment) ? route.query.employment[0] : route.query.employment
  const id = Number(raw)
  if (!raw || !Number.isInteger(id) || id <= 0) return
  await nextTick()
  await employmentCards.value.find(card => card.employmentId === id)?.focusCard()
}

async function openPersonPayout() {
  advancedProfileOpen.value = true
  await nextTick()
  await personProfilePanel.value?.focusPayout()
}

async function focusPanel(panel: string) {
  if (!(FOCUSABLE_PANELS as readonly string[]).includes(panel)) return
  // Konkrétní položka, na kterou se má doskočit. Povel ji nese proto, že
  // odrolovat na sekci nestačí: hláška mluví o jednom údaji a člověk by ho
  // v desítkách polí hledal očima.
  const fieldRaw = Array.isArray(route.query.field) ? route.query.field[0] : route.query.field
  const field = typeof fieldRaw === 'string' && fieldRaw !== '' ? fieldRaw : undefined
  const employmentId = Number(Array.isArray(route.query.employment) ? route.query.employment[0] : route.query.employment)
  const employmentPanel = (EMPLOYMENT_PANEL_SECTIONS as readonly string[]).includes(panel)
  if (!employmentPanel && panel !== 'statutory_evidence') advancedProfileOpen.value = true
  const query = { ...route.query }
  if (panel === 'registration' && query.environment === 'test') {
    await nextTick()
    delete query.environment
  }
  delete query.panel
  delete query.field
  await router.replace({ query })
  if (employmentPanel) {
    await nextTick()
    const cards = employmentCards.value
    const target = Number.isInteger(employmentId) && employmentId > 0
      ? cards.find(card => card.employmentId === employmentId)
      : panel === 'opening_balances'
        ? cards.find(card => card.holdsOpeningBalances)
        : cards.length === 1 ? cards[0] : undefined
    await target?.focusSection(panel, field)
    return
  }
  // Historie jména i adres jsou na záložce Identita karty osoby; bez přepnutí
  // by povel doskočil na prázdno, protože jiná záložka je nevykresluje.
  // Panel si doskok i vysvícení řídí sám — zná svoje pole i to, kdy je seznam
  // prázdný a musí se řádek nejdřív založit.
  if ((PROFILE_PANEL_SECTIONS as readonly string[]).includes(panel)) {
    await nextTick()
    await personProfilePanel.value?.focusSection(
      panel as ProfilePanelSection,
      field,
    )

    return
  }
  // Varování „chybí pojišťovna" nemá jen vysvítit sekci: panel rovnou otevře
  // nový záznam (u prázdné sekce) a postaví kurzor do pole, které chybí.
  if (panel === 'statutory_evidence' && field?.startsWith('statutory.') === true) {
    await nextTick()
    if (await statutoryPanel.value?.revealSection(field.slice('statutory.'.length))) return
  }
  if (field !== undefined) {
    await nextTick()
    if (revealField(fieldSelector(field))) return
  }
  await nextTick()
  const target = document.querySelector(`[data-panel-anchor="${panel}"]`)
  if (target === null) return
  // Odrolovat na sbalený panel je totéž jako neudělat nic — kdo si zákonnou
  // evidenci předtím zavřel, dostal by prázdnou hlavičku a hledal by dál.
  target.querySelector('details')?.setAttribute('open', '')
  const before = window.scrollY
  target.scrollIntoView({ behavior: 'smooth', block: 'start' })
  /*
   * Plynulý scroll umí prohlížeč vypnout (Chrome „Smooth Scrolling") a pak
   * `scrollIntoView` s `behavior: 'smooth'` NEUDĚLÁ NIC — ověřeno: `smooth`
   * skončil na 0 px, `auto` na cíli. Povel by tak u části uživatelů tiše
   * vyzněl naprázdno: panel by se rozbalil, ale stránka by zůstala nahoře.
   * Když se tedy nic nepohnulo, doskočí se natvrdo. (Cíl už nahoře = scroll
   * nemá kam jít; druhé volání je pak neškodné nic.)
   */
  window.setTimeout(() => {
    if (window.scrollY === before) target.scrollIntoView({ block: 'start' })
  }, 300)
}

/**
 * Kliknutí na chybějící údaj — ze značky v seznamu i z výčtu na kartě.
 *
 * Vede TÍMŽ povelem `?person=&panel=&field=`, jaký už používají chybové hlášky
 * jinde v aplikaci; druhý mechanismus doskoku by se s tímhle rozešel. Hlídač
 * nad `route.query` si povel převezme a `focusPanel()` doskočí — funguje to
 * tedy stejně, ať je karta zavřená (nejdřív se otevře) nebo už otevřená.
 *
 * Chybějící pracovní vztah panel nemá: není to pole na kartě, je to celý
 * záznam, který se musí založit. Otevře se proto rovnou formulář nového vztahu.
 */
async function openDataGap(personId: number, gap: PayrollPersonDataGap) {
  if (gap.panel === null) {
    const listed = people.value.find(item => item.id === personId)
    if (expandedId.value !== personId) {
      if (listed) {
        await toggleDetail(listed)
      } else {
        await router.push({ query: { ...route.query, person: String(personId) } })
      }
    }
    await nextTick()
    startCreate(personId)

    return
  }

  const query: LocationQueryRaw = {
    ...route.query,
    person: String(personId),
    panel: gap.panel,
  }
  if (gap.field !== null) {
    query.field = gap.field
  } else {
    delete query.field
  }
  await router.push({ query })
}

/**
 * Zakládání zaměstnance nemá vlastní routu — formulář otevírá tlačítko na téhle
 * stránce. Aby na něj šlo odkázat zvenčí (globální „+" v hlavičce, klávesová
 * zkratka), přijímá stránka povel `?new=1`.
 *
 * Povel se z adresy hned uklidí: je jednorázový, ne stav obrazovky. Bez úklidu
 * by tlačítko Zpět nebo obnovení stránky formulář otevřely znovu a přepsaly
 * rozepsaná data prázdným.
 *
 * Úklid musí proběhnout PŘED otevřením formuláře — `router.replace` je
 * plnohodnotná navigace, takže na ni sáhne `scrollBehavior` routeru; ten má pro
 * odebrání jednorázového povelu výjimku (viz router), aby stránkou necuknul.
 */
async function openFromCreateCommand() {
  const raw = Array.isArray(route.query.new) ? route.query.new[0] : route.query.new
  if (raw !== '1') return
  const query = { ...route.query }
  delete query.new
  await router.replace({ query })
  openEmployeeForm()
}

/*
 * Rychlá akce ze seznamu míří na TUTÉŽ routu, jen s jinými parametry — Vue
 * Router proto komponentu nepřemontuje a `onMounted` už znovu neproběhne. Bez
 * tohohle hlídače by kliknutí na „Zákonná evidence" jen tiše přepsalo adresu
 * a na obrazovce by se nestalo nic. Totéž platí pro „+ → Nový zaměstnanec",
 * když už na seznamu stojím.
 */
watch(() => [route.query.person, route.query.panel, route.query.new, route.query.employment, route.query.field] as const, async ([person, panel, isNew, employment], [,,, previousEmployment]) => {
  const raw = Array.isArray(person) ? person[0] : person
  const id = typeof raw === 'string' && raw !== '' ? Number(raw) : null
  const employmentRaw = Array.isArray(employment) ? employment[0] : employment
  const employmentId = typeof employmentRaw === 'string' ? Number(employmentRaw) : null
  const hasEmployment = employmentId !== null && Number.isInteger(employmentId) && employmentId > 0
  const currentHasEmployment = hasEmployment && selectedDetail.value?.employments.some(item => item.id === employmentId)
  if ((id !== null && Number.isInteger(id) && id > 0 && id !== expandedId.value)
    || (hasEmployment && !currentHasEmployment)) {
    await openFromQuery()
  }
  const requested = Array.isArray(panel) ? panel[0] : panel
  if (typeof requested === 'string' && requested !== '') await focusPanel(requested)
  else if (employment !== previousEmployment) await focusEmployment()
  if (isNew !== undefined) await openFromCreateCommand()
})

/**
 * Od kdy firma vede mzdy v MyÚčtu. Karta vztahu z toho pozná zaměstnance, který
 * nastoupil dřív — takový potřebuje počáteční stavy, jinak jeho mzda nespočítá.
 * Výpadek nesmí shodit seznam, proto tichý fallback.
 */
const payrollStartPeriod = ref<string | null>(null)

async function loadBulkClosureCount() {
  if (!canWriteEmployment.value) return
  try {
    await bulkPeriodResolved
    const period = bulkRunPeriod.value
    const preview = await payrollApi.bulkClosurePreview(period === null ? {} : { period })
    // S obdobím běhu tlačítko slibuje totéž, co hlásí kontrola před během
    // a co dialog předvybere: dohody skončené před tímto měsícem.
    const counts = bulkClosureButtonCounts(preview, period)
    bulkClosureCount.value = counts.ready
    bulkClosureBlocked.value = counts.blocked
  } catch {
    bulkClosureCount.value = null
    bulkClosureBlocked.value = 0
  }
}

function onBulkClosureApplied() {
  void load()
  void loadBulkClosureCount()
}

/*
 * Z dialogu na kartu vztahu, který hromadně ukončit nejde. Návrat do běhu
 * (`?back=`) se tu nedělá: účetní jde rozhodnout o konci dohody, ne zpět.
 */
async function openBlockedClosureEmployment(target: { employee_id: number; employment_id: number }) {
  bulkBackPath.value = null
  await router.push({
    path: '/payroll/people',
    query: { person: String(target.employee_id), employment: String(target.employment_id) },
  })
  bulkClosureOpen.value = false
}

useWindowRefresh(() => refreshPeopleAndStatutoryEvidence(true), () => !loading.value
  && !showEmployeeForm.value && !cardSave.hasChanges.value && !cardSave.saving.value, { partial: true })

onMounted(async () => {
  // Začátek vedení mezd rozhoduje, jestli karta vztahu ukáže Počáteční stavy.
  // Doskok na ně (`panel=opening_balances`) proto musí počkat, až je známý.
  const startPeriod = payrollApi.capabilities()
    .then(data => data.state.start_period)
    .catch(() => null)
  // Uložené řazení se čte z preferencí, takže první stránka na ně musí počkat.
  await ensurePrefsLoaded()
  await load()
  void loadBulkClosureCount()
  await openFromQuery()
  payrollStartPeriod.value = await startPeriod
  const panel = Array.isArray(route.query.panel) ? route.query.panel[0] : route.query.panel
  if (typeof panel === 'string' && panel !== '') await focusPanel(panel)
  else await focusEmployment()
  await openFromCreateCommand()
})
</script>

<template>
  <div class="space-y-6">
    <PayrollJmhzReturnBar />
    <!--
      Zakládání zaměstnance schová seznam stejně jako editace osoby.
      Formulář se sice kreslil nad seznamem, ale „Přidat zaměstnance" je
      i uvnitř prázdného stavu dole — kdo klikl tam, zůstal odscrollovaný
      u seznamu a formulář nahoře vůbec neviděl.
    -->
    <header v-if="!editing && !showEmployeeForm" class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold text-neutral-900">{{ t('payroll.people.title') }}</h1>
        <p class="mt-1 max-w-3xl text-sm text-neutral-500">{{ t('payroll.people.subtitle') }}</p>
      </div>
      <button
        type="button"
        :class="btnFilled('primary')"
        :disabled="!canCreatePerson"
        :title="canCreatePerson ? undefined : t('payroll.people.create.permission_required')"
        data-test="add-employee"
        @click="openEmployeeForm"
      >
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
        {{ t('payroll.people.create.action') }}
      </button>
    </header>

    <form
      v-if="showEmployeeForm && !editing"
      class="rounded-xl border border-payroll-500/30 bg-surface p-4 shadow-sm sm:p-5"
      data-test="new-employee-form"
      @submit.prevent="createEmployee"
    >
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="text-base font-semibold text-neutral-900">{{ t('payroll.people.create.title') }}</h2>
          <p class="mt-1 text-sm text-neutral-500">{{ t('payroll.people.create.subtitle') }}</p>
          <!--
            Server při zakládání vyžaduje jen jméno, druh vztahu a datum
            nástupu (`PayrollPersonCreateValidator`). Rodné číslo, datum
            narození ani mzda povinné nejsou — a formulář to teď říká rovnou,
            místo aby to uživatel zkoušel.
          -->
          <p class="mt-1 text-xs text-neutral-500" data-test="new-employee-required-hint">{{ t('payroll.people.create.required_hint') }}</p>
        </div>
        <button type="button" :class="btnOutline('neutral')" @click="closeEmployeeForm">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
      </div>
      <div class="mt-4 grid min-w-0 grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <!--
          Jméno po částech, celé jméno se z nich složí — historická identita
          potřebuje křestní a příjmení zvlášť a server si je odvodit nesmí.
          Zdůvodnění, proč tu není i pole na celé jméno, je u `employeeForm`.
        -->
        <label class="min-w-0 text-xs text-neutral-600">
          {{ t('payroll.people.create.first_name') }} <RequiredMark />
          <input ref="employeeFirstName" v-model="employeeForm.first_name" required maxlength="96" autocomplete="off" class="mt-1 w-full min-w-0 rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employee-first-name">
        </label>
        <label class="min-w-0 text-xs text-neutral-600">
          {{ t('payroll.people.create.last_name') }} <RequiredMark />
          <input v-model="employeeForm.last_name" required maxlength="96" autocomplete="off" class="mt-1 w-full min-w-0 rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employee-last-name">
        </label>
        <p
          v-if="newEmployeeFullName"
          class="min-w-0 self-end pb-2 text-xs text-neutral-500 sm:col-span-2 lg:col-span-1"
          data-test="new-employee-full-name-preview"
        >
          {{ t('payroll.people.create.full_name_preview', { name: newEmployeeFullName }) }}
        </p>
        <label class="min-w-0 text-xs text-neutral-600">
          {{ t('payroll.people.create.relation_type') }} <RequiredMark />
          <SearchableSelect
            v-model="employeeForm.relation_type"
            class="mt-1"
            :options="relationOptions"
            :clearable="false"
            accent="payroll"
            data-test="new-employee-relation"
          />
        </label>
        <label class="min-w-0 text-xs text-neutral-600">
          {{ t('payroll.people.create.planned_start') }} <RequiredMark />
          <DateInput v-model="employeeForm.planned_start_on" required class="mt-1 w-full min-w-0 rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employee-planned-start" />
        </label>
        <label class="min-w-0 text-xs text-neutral-600">
          {{ t('payroll.common.personal_number') }}
          <input
            v-model="employeeForm.employment_code"
            maxlength="64"
            autocomplete="off"
            :aria-invalid="newEmployeeCodeInvalid"
            class="mt-1 w-full min-w-0 rounded-md border bg-surface px-3 py-2 text-sm"
            :class="newEmployeeCodeInvalid ? 'border-danger-500' : 'border-neutral-300'"
            data-test="new-employee-code"
          >
          <span v-if="newEmployeeCodeInvalid" class="mt-1 block text-xs text-danger-700" role="alert" data-test="new-employee-code-error">
            {{ t('payroll.common.personal_number_invalid') }}
          </span>
          <span v-else class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.create.personal_number_hint') }}</span>
        </label>
      </div>

      <PayrollAgreementTemplatePicker
        v-if="isAgreementRelation(employeeForm.relation_type)"
        class="mt-4"
        :relation-type="employeeForm.relation_type"
        :disabled="savingEmployee"
        :can-open-catalog="auth.canRead('payroll.settings')"
        @apply="applyEmployeeAgreement"
      />
      <div class="mt-3 grid min-w-0 grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <label class="text-xs text-neutral-600">
          {{ t('payroll.people.fixed_end') }}
          <DateInput v-model="employeeForm.fixed_term_end_on" :min="employeeForm.planned_start_on" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employee-fixed-end" />
        </label>
        <template v-if="employeeAgreement">
          <label class="text-xs text-neutral-600">
            {{ t('payroll.people.remuneration.type') }}
            <select :value="employeeAgreement.remunerationType ?? ''" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employee-agreement-mode" @change="changeEmployeeAgreementMode">
              <option value="">{{ t('payroll.people.remuneration.basis_kind_empty') }}</option>
              <option value="monthly">{{ t('payroll.people.remuneration.monthly_reward') }}</option>
              <option value="hourly">{{ t('payroll.people.remuneration.hourly_reward') }}</option>
            </select>
          </label>
          <label v-if="employeeAgreement.remunerationType !== null" class="text-xs text-neutral-600">
            {{ t(employeeAgreement.remunerationType === 'hourly' ? 'payroll.people.remuneration.hourly_rate' : 'payroll.people.remuneration.monthly_reward') }} <RequiredMark />
            <input v-model="employeeAgreement.amount" inputmode="decimal" required class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employee-agreement-amount">
          </label>
          <label v-if="employeeAgreement.remunerationType === 'hourly'" class="text-xs text-neutral-600">
            {{ t('payroll.people.remuneration.basis') }} <RequiredMark />
            <input v-model="employeeAgreement.basis" maxlength="255" required class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employee-agreement-basis">
            <span class="mt-1 block">{{ t('payroll.people.remuneration.basis_hint') }}</span>
          </label>
          <label class="text-xs text-neutral-600">
            {{ t('payroll.people.weekly_hours') }}
            <input v-model="employeeAgreement.weeklyHours" inputmode="decimal" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employee-agreement-hours">
          </label>
          <label class="text-xs text-neutral-600">
            {{ t('payroll.agreement_templates.work_place') }}
            <input v-model="employeeAgreement.workPlace" maxlength="255" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employee-agreement-work-place">
          </label>
          <label class="text-xs text-neutral-600">
            {{ t('payroll.people.regular_workplace') }}
            <input v-model="employeeAgreement.regularWorkplace" maxlength="255" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm">
          </label>
        </template>
        <template v-else>
          <label class="min-w-0 text-xs text-neutral-600">
            {{ t('payroll.people.create.monthly_gross') }}
            <input v-model.number="employeeForm.monthly_gross" type="number" min="0" step="1" class="mt-1 w-full min-w-0 rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employee-monthly-gross">
          </label>
          <label class="min-w-0 text-xs text-neutral-600">
            {{ t('payroll.people.weekly_hours') }}
            <input v-model="employeeForm.weekly_hours" inputmode="decimal" class="mt-1 w-full min-w-0 rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employee-weekly-hours">
          </label>
        </template>
      </div>

      <div class="mt-3 grid min-w-0 grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <label v-if="officeOptions.length > 0" class="min-w-0 text-xs text-neutral-600">
          {{ t('payroll.people.office_label') }}
          <SearchableSelect
            :model-value="employeeForm.office_id"
            :options="officeOptions"
            :selected-option="selectedNewEmployeeOffice"
            :clearable="false"
            :placeholder="t('payroll.people.office_select')"
            accent="payroll"
            class="mt-1"
            data-test="new-employee-office"
            @update:model-value="employeeForm.office_id = $event === null ? null : Number($event)"
          />
        </label>
        <label class="min-w-0 text-xs text-neutral-600">
          {{ t('payroll.people.create.health_insurer') }}
          <select v-model="employeeForm.health_insurer_code" class="mt-1 w-full min-w-0 rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employee-insurer">
            <option value="">{{ t('payroll.people.statutory_evidence.insurer_unset') }}</option>
            <option v-for="insurer in insurerOptions" :key="insurer.value" :value="insurer.value">{{ insurer.label }}</option>
          </select>
          <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.create.health_insurer_hint') }}</span>
        </label>
      </div>

      <details class="group mt-4 rounded-lg border border-neutral-200" data-test="new-employee-advanced">
        <summary class="flex cursor-pointer list-none items-center gap-2 px-3 py-2">
          <svg class="h-4 w-4 shrink-0 text-neutral-500 transition-transform group-open:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6" /></svg>
          <span class="min-w-0">
            <span class="block text-xs font-semibold text-neutral-900">{{ t('payroll.people.create.advanced_title') }}</span>
            <span class="mt-0.5 block text-xs text-neutral-500">{{ t('payroll.people.create.advanced_hint') }}</span>
          </span>
        </summary>
        <div class="grid min-w-0 grid-cols-1 gap-3 border-t border-neutral-200 p-3 sm:grid-cols-2 lg:grid-cols-3">
          <label class="min-w-0 text-xs text-neutral-600">
            {{ t('payroll.people.create.birth_number') }}
            <input v-model="employeeForm.birth_number" class="mt-1 w-full min-w-0 rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" inputmode="numeric" autocomplete="off" data-test="new-employee-birth-number">
            <span class="mt-1 block text-xs text-neutral-500">
              {{ t('payroll.people.quick_edit.birth_number_optional_hint') }}
            </span>
          </label>
          <label class="min-w-0 text-xs text-neutral-600">
            {{ t('payroll.people.create.birth_date') }}
            <DateInput v-model="employeeForm.birth_date" class="mt-1 w-full min-w-0 rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employee-birth-date" />
            <span v-if="derivedBirthDate !== '' && employeeForm.birth_date === derivedBirthDate" class="mt-1 block text-xs text-neutral-500" data-test="new-employee-birth-date-derived">
              {{ t('payroll.people.create.birth_date_from_birth_number') }}
            </span>
          </label>
          <label class="min-w-0 text-xs text-neutral-600">
            {{ t('payroll.people.create.birth_surname') }}
            <input v-model="employeeForm.birth_surname" maxlength="96" autocomplete="off" class="mt-1 w-full min-w-0 rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employee-birth-surname" @input="onNewEmployeeBirthSurnameInput">
            <span class="mt-1 block text-xs text-neutral-500">
              {{ t('payroll.people.create.birth_surname_hint') }}
            </span>
          </label>
        </div>
      </details>
      <!--
        Tři otázky pro ČSSZ. Sbalené a s předvybraným „ne": u drtivé většiny
        firem je odpověď třikrát ne a nikdo je nemusí otevírat. Kdyby se
        neptaly tady, poznala by je účetní až u zmrazení měsíčního hlášení.
      -->
      <JmhzRelationQuestions
        v-model:apz-status="employeeForm.jmhz_apz_contribution_status"
        v-model:apz-instrument-code="employeeForm.jmhz_apz_instrument_code"
        v-model:functional-benefits="employeeForm.jmhz_functional_benefits_status"
        v-model:temporary-assignment="employeeForm.jmhz_temporary_assignment_status"
        :disabled="savingEmployee"
      />
      <p v-if="employeeError" class="mt-4 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700" role="alert" data-test="new-employee-error">
        {{ employeeError }}
      </p>
      <div class="mt-4 flex flex-wrap justify-end gap-2">
        <button type="button" :class="btnOutline('neutral')" @click="closeEmployeeForm">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
        <button type="submit" :class="btnFilled('primary')" :disabled="savingEmployee">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ t(savingEmployee ? 'common.saving' : 'common.save') }}
        </button>
        <button type="submit" value="next" :class="btnOutline('primary')" :disabled="savingEmployee" data-test="new-employee-save-next">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
          {{ t('payroll.people.create.save_next') }}
        </button>
      </div>
    </form>

    <p
      v-if="employeeError && !showEmployeeForm"
      class="rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
      role="alert"
      data-test="new-employee-error"
    >
      {{ employeeError }}
    </p>

    <section
      v-if="createdEmployeeId !== null && createdEmployeeId === expandedId"
      class="rounded-xl border border-success-500/30 bg-success-50 p-4 text-sm text-success-800"
      data-test="employee-created-next"
    >
      <p class="font-medium">{{ t('payroll.people.create.next_steps') }}</p>
      <p class="mt-1 text-xs">{{ t('payroll.people.create.next_steps_hint') }}</p>
      <p v-if="createdEmploymentNeedsStart" class="mt-2 text-xs" data-test="employee-created-start-hint">
        {{ t('payroll.people.create.next_start_hint') }}
        <button type="button" class="font-semibold underline" @click="employmentSection?.scrollIntoView?.({ block: 'start' })">{{ t('payroll.people.employments_title') }}</button>
      </p>
    </section>

    <section v-if="!editing && !showEmployeeForm" class="rounded-xl border border-neutral-200 bg-surface p-3 shadow-sm sm:p-4">
      <div class="flex min-w-0 flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
        <div class="grid min-w-0 flex-1 grid-cols-1 gap-3 sm:grid-cols-[minmax(0,1fr)_14rem] lg:min-w-[30rem]" data-test="people-toolbar-filters">
          <label class="min-w-0 text-xs font-medium text-neutral-600">
            {{ t('payroll.people.search') }}
            <div class="relative mt-1">
              <svg class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.search" /></svg>
              <input v-model="searchQuery" type="search" class="h-9 w-full min-w-0 rounded-md border border-neutral-300 bg-surface pl-9 pr-3 text-sm" :placeholder="t('payroll.people.search_placeholder')" data-test="people-search">
            </div>
          </label>
          <label class="min-w-0 text-xs font-medium text-neutral-600">
            {{ t('payroll.people.filter') }}
            <SearchableSelect
              v-model="peopleFilter"
              class="mt-1"
              :options="filterOptions"
              :clearable="false"
              accent="payroll"
              data-test="people-filter"
            />
          </label>
        </div>
        <div class="flex min-w-0 flex-wrap gap-2 lg:justify-end">
          <RouterLink
            :to="{ name: 'payroll-quick-inputs' }"
            class="whitespace-nowrap"
            :class="btnOutline('primary')"
            data-test="quick-inputs-link"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.coin" /></svg>
            {{ t('payroll.people.quick_inputs') }}
          </RouterLink>
          <ActionBar :actions="peopleBulkActions" :more-label="t('payroll.people.more_functions')" />
        </div>
      </div>
    </section>

    <!-- Seznam zúžený odkazem z nálezu kontroly před během: řekne proč a nabídne cestu zpět. -->
    <div
      v-if="peopleFilter === 'run_finding' && runFinding !== null && !editing && !showEmployeeForm"
      class="flex flex-wrap items-center gap-3 rounded-lg border border-primary-500/30 bg-primary-50 p-3 text-sm text-primary-800"
      data-test="people-run-finding"
    >
      <p class="min-w-0 flex-1">
        {{ t('payroll.people.run_finding.hint', { period: formatPeriod(runFinding.period), count: total }, total) }}
      </p>
      <RouterLink
        :to="{ name: 'payroll-runs', query: { period: runFinding.period } }"
        :class="[btnOutlineSm('primary'), 'whitespace-nowrap']"
        data-test="people-run-finding-back"
      >
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
        {{ t('payroll.people.run_finding.back') }}
      </RouterLink>
      <button
        type="button"
        :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']"
        data-test="people-run-finding-clear"
        @click="peopleFilter = 'active'"
      >
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
        {{ t('payroll.people.run_finding.clear') }}
      </button>
    </div>

    <PayrollStatutoryBulkDefaultsDialog
      v-if="statutoryBulkOpen"
      :effective-on="statutoryBulkEffectiveOn"
      :employee-ids="statutoryBulkEmployeeIds"
      period-editable
      @close="statutoryBulkOpen = false; statutoryBulkEmployeeIds = null"
      @applied="load()"
    />

    <PayrollDeclarationSignBulkDialog
      v-if="declarationSignBulkOpen"
      :employee-ids="declarationSignEmployeeIds"
      :period="declarationSignaturePeriod"
      @close="declarationSignBulkOpen = false"
      @applied="load()"
    />

    <PayrollTaxpayerDeclarationDialog
      v-if="taxpayerDeclarationsOpen && canReadSensitive"
      @close="taxpayerDeclarationsOpen = false"
    />

    <PayrollDeclarationSignatureDatesDialog
      v-if="declarationSignatureDatesOpen"
      :period="declarationSignaturePeriod"
      @close="declarationSignatureDatesOpen = false"
      @applied="refreshPeopleAndStatutoryEvidence()"
    />

    <PayrollHealthInsurerBulkDialog
      v-if="healthInsurerBulkOpen"
      :period-start="statutoryBulkEffectiveOn"
      @close="healthInsurerBulkOpen = false"
      @applied="load()"
    />

    <PayrollPayoutDefaultsBulkDialog
      v-if="payoutDefaultsOpen"
      :employee-ids="payoutDefaultsEmployeeIds"
      @close="payoutDefaultsOpen = false; payoutDefaultsEmployeeIds = null"
      @applied="load()"
    />

    <PayrollWorkplaceBulkFillDialog
      v-if="workplaceBulkOpen"
      :period-start="statutoryBulkEffectiveOn"
      :employment-ids="null"
      @close="workplaceBulkOpen = false"
      @applied="load()"
    />

    <PayrollTermsBulkEditDialog
      v-if="termsBulkOpen"
      :period-start="statutoryBulkEffectiveOn"
      @close="termsBulkOpen = false"
      @applied="load()"
    />

    <PayrollBulkClosureDialog
      v-if="bulkClosureOpen"
      :period="bulkClosurePeriod"
      @close="bulkClosureOpen = false"
      @applied="onBulkClosureApplied"
      @open-employment="openBlockedClosureEmployment"
    />

    <div v-if="editing && loadingDetailId !== null" class="h-24 animate-pulse rounded-lg bg-neutral-100" />

    <div
      v-else-if="expandedId !== null && details[expandedId]"
      class="space-y-4"
      data-test="selected-person-editor"
    >
      <!--
        Nahoře musí být vidět, KOHO upravuji. Jméno bere zobrazovanou podobu —
        u osoby, která má vyplněné jen celé jméno, jsou pole Jméno a Příjmení
        prázdná a formulář by jinak vypadal anonymně.
      -->
      <div class="sticky top-0 z-10 -mx-3 border-b border-neutral-200 bg-surface/95 px-3 py-3 backdrop-blur sm:-mx-4 sm:px-4">
        <nav class="text-xs text-neutral-500" aria-label="breadcrumb" data-test="person-breadcrumbs">
          <ol class="flex flex-wrap items-center gap-1">
            <li>
              <RouterLink :to="{ name: 'payroll-dashboard' }" class="hover:text-neutral-700 hover:underline">
                {{ t('payroll.people.breadcrumbs.payroll') }}
              </RouterLink>
            </li>
            <li aria-hidden="true">›</li>
            <li>
              <button type="button" class="cursor-pointer hover:text-neutral-700 hover:underline" data-test="breadcrumb-people" @click="backToList">
                {{ t('payroll.people.breadcrumbs.people') }}
              </button>
            </li>
            <li aria-hidden="true">›</li>
            <li class="font-medium text-neutral-800" aria-current="page">{{ selectedName }}</li>
          </ol>
        </nav>
        <div class="mt-2 flex flex-wrap items-start justify-between gap-3">
          <div class="min-w-0">
            <h1 class="truncate text-xl font-semibold text-neutral-900" data-test="person-header-name">
              {{ selectedName }}
            </h1>
            <div class="mt-1 flex flex-wrap items-center gap-1.5 text-xs">
              <span
                v-if="selectedSummary"
                class="rounded-full px-2 py-1 font-medium"
                :class="selectedSummary.is_active ? 'bg-success-50 text-success-600' : 'bg-neutral-100 text-neutral-600'"
              >{{ statusLabel(selectedSummary.is_active) }}</span>
              <!--
                V hlavičce je jen POČET; co přesně chybí, vypisuje souhrn hned
                pod ní. Dřív se do štítku vešel výčet názvů a hlavička se pak na
                notebooku zalomila do tří řádků, takže jméno osoby uteklo z očí.
              -->
              <PersonDataGapBadge
                v-if="selectedSummary"
                :gaps="selectedSummary.data_gaps ?? []"
                :counts="selectedSummary.data_gap_counts ?? null"
                test-id="person-header-data-gap"
                @open="gap => openDataGap(selectedSummary!.id, gap)"
              />
              <DppAnnualHoursBadge
                v-if="selectedSummary?.dpp_annual_hours"
                :hours="selectedSummary.dpp_annual_hours"
                test-id="person-header-dpp-hours"
              />
              <span class="text-neutral-500" data-test="person-header-employments">
                {{ t('payroll.people.header_employments', { count: selectedEmploymentCount }, selectedEmploymentCount) }}
              </span>
            </div>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <button type="button" :class="btnOutline('neutral')" data-test="back-to-people" @click="backToList">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.uturn" /></svg>
              {{ t('payroll.people.back_to_list') }}
            </button>
            <ActionBar v-if="personActions.some(action => action.show)" :actions="personActions" />
          </div>
        </div>
        <nav class="mt-2 flex flex-wrap gap-1" :aria-label="t('payroll.people.profile.tabs.label')" data-test="person-section-navigation">
          <button type="button" :class="btnOutlineSm('neutral')" @click="quickEditSection?.scrollIntoView?.({ block: 'start' })">
            {{ t('payroll.people.quick_edit.title') }}
          </button>
          <button type="button" :class="btnOutlineSm('neutral')" data-test="person-nav-payout" @click="openPersonPayout">
            {{ t('payroll.people.profile.tabs.payout') }}
          </button>
          <button type="button" :class="btnOutlineSm('neutral')" @click="focusPanel('statutory_evidence')">
            {{ t('payroll.people.statutory_evidence.title') }}
          </button>
          <button type="button" :class="btnOutlineSm('neutral')" @click="employmentSection?.scrollIntoView?.({ block: 'start' })">
            {{ t('payroll.people.employments_title') }}
          </button>
        </nav>
      </div>

      <!--
        „Co u téhle osoby chybí" patří NAHORU, nad formuláře. Účetní si stěžuje,
        že neví, co má dělat — odpověď tedy nesmí být schovaná pod třemi panely.
        Nic z toho neblokuje uložení; každá položka jen doskočí tam, kde se
        vyplňuje.
      -->
      <PersonDataGapSummary
        :gaps="selectedSummary?.data_gaps ?? []"
        @open="gap => openDataGap(expandedId!, gap)"
      />

      <div ref="quickEditSection" class="scroll-mt-40">
        <PayrollPersonQuickEdit
          :person-id="expandedId"
          :can-write="canQuickEditPerson"
          :can-read-sensitive="auth.canRead('payroll.person.read_sensitive')"
          @saved="updateQuickEdit"
        />
      </div>

      <div data-panel-anchor="statutory_evidence" class="scroll-mt-40">
        <PayrollPersonStatutoryEvidencePanel
          ref="statutoryPanel"
          :person-id="expandedId"
          :can-write="auth.canWrite('payroll.person.write')"
          :employment-start-on="selectedEmploymentStartOn"
          @saved="refreshDataGaps(expandedId)"
        />
      </div>

      <details
        class="group overflow-hidden rounded-xl border border-neutral-200 bg-surface shadow-sm"
        data-test="advanced-person-profile"
        :open="advancedProfileOpen"
        @toggle="toggleAdvancedProfile"
      >
        <summary class="cursor-pointer list-none px-4 py-4 sm:px-6">
          <span class="flex min-w-0 items-start justify-between gap-3">
            <span class="min-w-0">
              <span class="block text-sm font-semibold text-neutral-900">
                {{ t('payroll.people.quick_edit.advanced_title') }}
              </span>
              <span class="mt-1 block text-xs text-neutral-500">
                {{ t('payroll.people.quick_edit.advanced_hint') }}
              </span>
            </span>
            <svg class="mt-0.5 h-5 w-5 shrink-0 text-neutral-500 transition-transform group-open:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path d="m6 9 6 6 6-6" />
            </svg>
          </span>
        </summary>
        <div v-if="advancedProfileOpen" class="space-y-4 border-t border-neutral-200 p-3 sm:p-4">
          <PayrollPersonProfilePanel
            ref="personProfilePanel"
            :person-id="expandedId"
            :can-write="auth.canWrite('payroll.person.write')"
            :can-read-sensitive="auth.canRead('payroll.person.read_sensitive')"
            :relation-types="details[expandedId].relation_types"
            @saved="updatePersonProfile"
          />
          <div data-panel-anchor="dependants" class="scroll-mt-24">
            <PayrollPersonDependantsPanel
              :person-id="expandedId"
              :employment-starts-on="firstEmploymentStart(expandedId)"
              :can-write="auth.canWrite('payroll.person.write')"
            />
          </div>
          <div data-panel-anchor="foreign_permit" class="scroll-mt-24">
            <PayrollPersonForeignPermitPanel
              :person-id="expandedId"
              :can-write="auth.canWrite('payroll.person.write') && auth.canRead('documents')"
              :can-read-documents="auth.canRead('documents')"
            />
          </div>
          <div data-panel-anchor="taxable_income_requests" class="scroll-mt-24">
            <PayrollPersonTaxableIncomeRequestsPanel
              :person-id="expandedId"
              :can-write="auth.canWrite('payroll.person.write')"
            />
          </div>
          <div data-panel-anchor="pension_requests" class="scroll-mt-24">
            <PayrollPersonPensionRequestsPanel
              :person-id="expandedId"
              :can-write="auth.canWrite('payroll.person.write')"
            />
          </div>
        </div>
      </details>

      <section ref="employmentSection" class="scroll-mt-40 space-y-3 rounded-xl border border-neutral-200 bg-surface p-3 shadow-sm sm:p-4" data-test="person-employments">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h2 class="text-sm font-semibold text-neutral-900">{{ t('payroll.people.employments_title') }}</h2>
          <p class="text-xs text-neutral-500">{{ t('payroll.people.detail_hint') }}</p>
        </div>
        <form v-if="creatingForId === expandedId && newEmployment" class="grid grid-cols-1 gap-3 rounded-lg border border-payroll-500/30 bg-payroll-50 p-4 sm:grid-cols-2 lg:grid-cols-4" data-test="new-employment-form" @submit.prevent="saveNew(expandedId)">
          <!--
            Kód vztahu tu není. Server ho vygeneruje jako pořadové číslo u osoby
            a nepotřebuje ho žádný zákonný výstup; kdo importuje docházku, změní
            si označení přes „…" na kartě vztahu.
          -->
          <label class="text-xs text-neutral-600">
            {{ t('payroll.people.relation_type') }} <RequiredMark />
            <SearchableSelect v-model="newEmployment.relation_type" class="mt-1" :options="relationOptions" :clearable="false" accent="payroll" data-test="new-employment-relation" />
          </label>
          <PayrollAgreementTemplatePicker
            v-if="newEmployment.relation_type === 'dpp' || newEmployment.relation_type === 'dpc'"
            class="sm:col-span-2 lg:col-span-4"
            :relation-type="newEmployment.relation_type"
            :disabled="savingNew"
            :can-open-catalog="auth.canRead('payroll.settings')"
            @apply="applyNewEmploymentAgreement"
          />
          <label class="text-xs text-neutral-600">{{ t('payroll.people.planned_start') }} <RequiredMark /><DateInput v-model="newEmployment.terms.planned_start_on" required :class="['mt-1 w-full rounded-md border bg-surface px-3 py-2 text-sm', newEmploymentFieldClass('planned_start_on')]" data-test="new-employment-planned-start" /><FieldNote :error="newEmploymentFieldError('planned_start_on')" /></label>
          <label class="text-xs text-neutral-600">
            {{ t('payroll.people.fixed_end') }}
            <DateInput v-model="newEmployment.terms.fixed_term_end_on" :min="newEmployment.terms.planned_start_on" :class="['mt-1 w-full rounded-md border bg-surface px-3 py-2 text-sm', newEmploymentFieldClass('fixed_term_end_on')]" data-test="new-employment-fixed-end" />
            <FieldNote :error="newEmploymentFieldError('fixed_term_end_on')" />
          </label>
          <label v-if="officeOptions.length > 0" class="text-xs text-neutral-600">
            {{ t('payroll.people.office_label') }} <RequiredMark />
            <SearchableSelect
              :model-value="newEmployment.terms.office_id"
              :options="officeOptions"
              :selected-option="selectedOfficeOption"
              :clearable="false"
              required
              :placeholder="t('payroll.people.office_select')"
              accent="payroll"
              class="mt-1"
              data-test="new-employment-office"
              @update:model-value="newEmployment.terms.office_id = $event === null ? null : Number($event)"
            />
            <FieldNote :error="newEmploymentFieldError('office_id')" />
          </label>
          <label class="text-xs text-neutral-600">
            {{ t('payroll.people.work_schedule_mode.label') }}
            <select v-model="newEmployment.terms.work_schedule_mode" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employment-work-schedule-mode">
              <option :value="undefined">{{ t('payroll.people.work_schedule_mode.default') }}</option>
              <option value="calendar">{{ t('payroll.people.work_schedule_mode.calendar') }}</option>
              <option value="shift_plan">{{ t('payroll.people.work_schedule_mode.shift_plan') }}</option>
            </select>
          </label>
          <label class="text-xs text-neutral-600">{{ t('payroll.people.weekly_hours') }}<input v-model="newEmployment.terms.weekly_hours" inputmode="decimal" :class="['mt-1 w-full rounded-md border bg-surface px-3 py-2 text-sm', newEmploymentFieldClass('weekly_hours')]" data-test="new-employment-weekly-hours"><FieldNote :error="newEmploymentFieldError('weekly_hours')" /></label>
          <label class="text-xs text-neutral-600">
            {{ t('payroll.people.remuneration.type') }}
            <select v-model="newEmployment.terms.remuneration_type" :class="['mt-1 w-full rounded-md border bg-surface px-3 py-2 text-sm', newEmploymentFieldClass('remuneration_type')]" :aria-invalid="newEmploymentInvalidField === 'remuneration_type'" data-test="new-employment-remuneration-type">
              <option :value="null">{{ t('payroll.people.remuneration.legacy') }}</option>
              <option value="monthly">{{ t(`payroll.people.remuneration.monthly_${['dpp', 'dpc'].includes(newEmployment.relation_type) ? 'reward' : 'wage'}`) }}</option>
              <option v-if="['employment', 'small_scale_employment', 'dpp', 'dpc'].includes(newEmployment.relation_type)" value="hourly">{{ t(`payroll.people.remuneration.hourly_${['dpp', 'dpc'].includes(newEmployment.relation_type) ? 'reward' : 'wage'}`) }}</option>
            </select>
            <FieldNote :error="newEmploymentFieldError('remuneration_type')" />
          </label>
          <label v-if="newEmployment.terms.remuneration_type === 'hourly'" class="text-xs text-neutral-600">
            {{ t('payroll.people.remuneration.hourly_rate') }} <RequiredMark />
            <input v-model="newEmploymentHourlyRate" inputmode="decimal" :class="['mt-1 w-full rounded-md border bg-surface px-3 py-2 text-sm', newEmploymentFieldClass('hourly_rate_minor')]" :aria-invalid="newEmploymentInvalidField === 'hourly_rate_minor'" data-test="new-employment-hourly-rate">
            <FieldNote :error="newEmploymentFieldError('hourly_rate_minor')" />
          </label>
          <label v-else class="text-xs text-neutral-600">{{ t(`payroll.people.remuneration.monthly_${['dpp', 'dpc'].includes(newEmployment.relation_type) ? 'reward' : 'wage'}`) }}<input v-model.number="newEmploymentMonthlyGross" type="number" min="0" step="0.01" :class="['mt-1 w-full rounded-md border bg-surface px-3 py-2 text-sm', newEmploymentFieldClass('monthly_gross_minor')]" data-test="new-employment-monthly-gross"><FieldNote :error="newEmploymentFieldError('monthly_gross_minor')" /></label>
          <label v-if="newEmployment.terms.remuneration_type === 'hourly'" class="text-xs text-neutral-600">
            {{ t('payroll.people.remuneration.basis_kind') }} <RequiredMark />
            <select v-model="newEmployment.terms.remuneration_basis_kind" :class="['mt-1 w-full rounded-md border bg-surface px-3 py-2 text-sm', newEmploymentFieldClass('remuneration_basis_kind')]" :aria-invalid="newEmploymentInvalidField === 'remuneration_basis_kind'" data-test="new-employment-remuneration-basis-kind">
              <option :value="null">{{ t('payroll.people.remuneration.basis_kind_empty') }}</option>
              <option v-for="kind in ['wage_statement', 'contract', 'agreement', 'internal_regulation', 'collective_agreement']" :key="kind" :value="kind">{{ t(`payroll.people.remuneration.basis_kinds.${kind}`) }}</option>
            </select>
            <FieldNote :error="newEmploymentFieldError('remuneration_basis_kind')" />
          </label>
          <label v-if="newEmployment.terms.remuneration_type === 'hourly'" class="text-xs text-neutral-600">
            {{ t('payroll.people.remuneration.basis') }} <RequiredMark />
            <input v-model="newEmployment.terms.remuneration_basis" maxlength="255" :class="['mt-1 w-full rounded-md border bg-surface px-3 py-2 text-sm', newEmploymentFieldClass('remuneration_basis')]" :aria-invalid="newEmploymentInvalidField === 'remuneration_basis'" data-test="new-employment-remuneration-basis">
            <FieldNote :error="newEmploymentFieldError('remuneration_basis')" />
            <span class="mt-1 block">{{ t('payroll.people.remuneration.basis_hint') }}</span>
          </label>
          <p v-if="newEmployment.terms.remuneration_type === 'hourly'" class="sm:col-span-2 text-xs text-warning-800" data-test="new-employment-hourly-warning">{{ t('payroll.people.remuneration.calculation_evidence') }}</p>
          <label v-if="newEmploymentBeforeTemplate" class="text-xs text-neutral-600">
            {{ t('payroll.agreement_templates.work_place') }}
            <input v-model="newEmployment.terms.work_place" maxlength="255" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employment-template-work-place">
          </label>
          <label v-if="newEmploymentBeforeTemplate" class="text-xs text-neutral-600">
            {{ t('payroll.people.regular_workplace') }}
            <input v-model="newEmployment.terms.regular_workplace" maxlength="255" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" data-test="new-employment-template-regular-workplace">
          </label>
          <label class="flex items-center gap-2 text-sm text-neutral-700"><input v-model="newEmployment.terms.is_primary" type="checkbox" class="rounded border-neutral-300 text-payroll-600">{{ t('payroll.people.primary') }}</label>
          <!-- Tytéž tři otázky pro ČSSZ jako u zakládání zaměstnance. -->
          <div class="sm:col-span-2 lg:col-span-4">
            <JmhzRelationQuestions
              v-model:apz-status="newEmployment.terms.jmhz_apz_contribution_status"
              v-model:apz-instrument-code="newEmployment.terms.jmhz_apz_instrument_code"
              v-model:functional-benefits="newEmployment.terms.jmhz_functional_benefits_status"
              v-model:temporary-assignment="newEmployment.terms.jmhz_temporary_assignment_status"
              :disabled="savingNew"
            />
          </div>
          <div v-if="newEmploymentOpenAgreements.length" class="rounded-lg border border-warning-500/30 bg-warning-50 p-3 text-sm sm:col-span-2 lg:col-span-4" role="alert" data-test="new-employment-open-agreement">
            <p class="font-medium text-warning-700">{{ t('payroll.people.open_agreement.title') }}</p>
            <ul class="mt-1 space-y-0.5 text-neutral-700">
              <li v-for="agreement in newEmploymentOpenAgreements" :key="agreement.employment_id">
                {{ t('payroll.people.open_agreement.item', {
                  code: agreement.code,
                  start: agreement.start_date ? formatDate(agreement.start_date) : '—',
                  end: agreement.end_date ? formatDate(agreement.end_date) : t('payroll.people.open_agreement.no_end'),
                }) }}
              </li>
            </ul>
            <p class="mt-1 text-neutral-600">{{ t('payroll.people.open_agreement.guidance') }}</p>
            <div class="mt-2 flex flex-wrap gap-2">
              <button v-for="agreement in newEmploymentOpenAgreements.filter(item => item.reusable)" :key="`reuse-${agreement.employment_id}`" type="button"
                :class="btnFilled('primary')" class="whitespace-nowrap" :disabled="savingNew" :data-test="`new-employment-reuse-${agreement.employment_id}`"
                @click="saveNew(expandedId, { use_open_agreement: agreement.employment_id })">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
                {{ agreement.extend_to
                  ? t('payroll.people.open_agreement.reuse_extend', { code: agreement.code, date: formatDate(agreement.extend_to) })
                  : t('payroll.people.open_agreement.reuse', { code: agreement.code }) }}
              </button>
              <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" :disabled="savingNew" data-test="new-employment-confirm-new"
                @click="saveNew(expandedId, { confirm_new_agreement: true })">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
                {{ t('payroll.people.open_agreement.create_new') }}
              </button>
            </div>
          </div>
          <p v-if="newEmploymentError" class="rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700 sm:col-span-2 lg:col-span-4" role="alert">{{ newEmploymentError }}</p>
          <div class="flex flex-wrap items-end justify-end gap-2 sm:col-span-2 lg:col-span-4">
            <button type="button" :class="btnOutline('neutral')" @click="creatingForId = null"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('common.cancel') }}</button>
            <button type="submit" :class="btnFilled('primary')" :disabled="savingNew"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('common.save') }}</button>
          </div>
        </form>
        <EmploymentCard
          v-for="employment in details[expandedId].employments"
          :key="employment.id"
          ref="employmentCards"
          :employment="employment"
          :test-registration="route.query.panel === 'registration' && route.query.environment === 'test' && route.query.employment === String(employment.id)"
          :can-open-agreement-templates="auth.canRead('payroll.settings')"
          :can-write="auth.canWrite('payroll.employment.write')"
          :can-write-time="auth.canWrite('payroll.time.write')"
          :can-write-person="auth.canWrite('payroll.person.write')"
          :can-read-sensitive="auth.canRead('payroll.person.read_sensitive')"
          :can-read-documents="auth.canRead('payroll.documents')"
          :can-write-documents="auth.canWrite('payroll.documents')"
          :payroll-start-period="payrollStartPeriod"
          :person-data-version="personDataVersion"
          :sibling-employments="details[expandedId].employments"
          @updated="updateEmployment(expandedId, $event)"
          @deleted="removeEmploymentFromDetail(expandedId, $event)"
          @merged="(employmentId, target) => reloadAfterMerge(expandedId!, employmentId, target)"
          @focus-statutory-evidence="focusPanel('statutory_evidence')"
        />
      </section>

      <!--
        JEDNO SPOLEČNÉ ULOŽIT pro celou kartu. Ukáže se, jen když je co
        uložit, a jmenuje sekce s rozdělanou prací — dřív měla karta až osm
        samostatných tlačítek a neuložená sekce při odchodu tiše zmizela.
      -->
      <div
        v-if="cardSave.hasChanges.value"
        class="sticky bottom-[var(--app-footer-height,0px)] z-20 -mx-3 border-t border-warning-500/40 bg-surface px-3 py-3 shadow-[0_-2px_10px_rgba(21,19,29,0.08)] sm:-mx-4 sm:px-4"
        role="region"
        :aria-label="t('payroll.people.card_save.title')"
        data-test="person-card-save-bar"
      >
        <div class="flex flex-wrap items-center justify-between gap-3">
          <p class="min-w-0 text-sm text-neutral-800">
            <span class="font-semibold">{{ t('payroll.people.card_save.unsaved', { count: unsavedSectionLabels.length }, unsavedSectionLabels.length) }}</span>
            <span class="ml-1 text-neutral-600" data-test="person-card-save-sections">{{ unsavedSectionLabels.join(', ') }}</span>
          </p>
          <div class="flex flex-wrap items-center gap-2">
            <button
              type="button"
              :class="[btnOutline('neutral'), 'whitespace-nowrap']"
              :disabled="cardSave.saving.value"
              data-test="person-card-discard"
              @click="cardSave.discardAll()"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
              {{ t('payroll.people.card_save.discard') }}
            </button>
            <button
              type="button"
              :class="[btnFilled('primary'), 'whitespace-nowrap']"
              :disabled="cardSave.saving.value"
              data-test="person-card-save"
              @click="saveCard"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
              {{ cardSave.saving.value ? t('common.saving') : t('payroll.people.card_save.save') }}
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- Během editace se seznam schová — jinak by u upravované osoby svítily i ostatní. -->
    <section v-if="!editing && !showEmployeeForm" class="rounded-xl border border-neutral-200 bg-surface shadow-sm" data-test="people-list">
      <div v-if="loading" class="space-y-3 p-4 sm:p-6">
        <div v-for="index in 5" :key="index" class="h-16 animate-pulse rounded-lg bg-neutral-100" />
      </div>

      <EmptyState
        v-else-if="loadFailed"
        variant="failed"
        dense
        data-test="load-failed"
        :message="t('payroll.people.load_failed_hint')"
        @action="load()"
      />

      <div v-else-if="!hasAnyPeople" class="p-8 text-center">
        <h2 class="text-base font-semibold text-neutral-900">{{ t('payroll.people.empty_title') }}</h2>
        <p class="mt-1 text-sm text-neutral-500">{{ t('payroll.people.empty_description') }}</p>
        <button
          type="button"
          :class="[btnFilled('primary'), 'mt-4']"
          :disabled="!canCreatePerson"
          :title="canCreatePerson ? undefined : t('payroll.people.create.permission_required')"
          data-test="empty-add-employee"
          @click="openEmployeeForm"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
          {{ t('payroll.people.create.action') }}
        </button>
      </div>

      <div v-else-if="people.length === 0" class="p-8 text-center">
        <h2 class="text-base font-semibold text-neutral-900">{{ t('payroll.people.no_results_title') }}</h2>
        <p class="mt-1 text-sm text-neutral-500">{{ t('payroll.people.no_results_description') }}</p>
      </div>

      <template v-else>
        <div class="hidden md:block">
          <div class="flex flex-wrap items-center justify-end gap-2 border-b border-neutral-200 px-4 py-2">
            <ColumnPicker class="hidden md:block" :ctrl="tbl" reorderable />
            <DensityToggle class="hidden md:block" :ctrl="tbl" />
          </div>
          <div class="overflow-x-auto">
          <table v-column-labels="tbl" class="min-w-full divide-y divide-neutral-200 text-sm" :class="tbl.densityClass.value">
            <thead>
              <tr class="text-left text-xs uppercase tracking-wide text-neutral-500">
                <template v-for="column in visibleColumns" :key="column.key">
                <th
                  v-if="NOT_SORTABLE_COLUMNS.includes(column.key)"
                  scope="col"
                  class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wide text-neutral-500"
                  v-bind="columnDrag.headerAttrs(column.key)"
                ><ColumnDragHandle /> {{ t(column.labelKey) }}</th>
                <SortableTh
                  v-else
                  v-bind="columnDrag.headerAttrs(column.key)"
                  reorderable
                  class="px-4 py-3"
                  :label="t(column.labelKey)"
                  :sort-key="column.key"
                  :sort="activeSort"
                  :align="RIGHT_ALIGNED_COLUMNS.includes(column.key) ? 'right' : 'left'"
                  :data-test="`people-sort-${column.key}`"
                  @toggle="onSortToggle"
                />
                </template>
                <th class="px-4 py-3 text-right">
                  <button
                    v-if="activeSort"
                    type="button"
                    class="inline-flex h-6 w-6 items-center justify-center rounded text-neutral-500 hover:bg-neutral-200 hover:text-neutral-800"
                    :title="t('common.reset_sort')"
                    :aria-label="t('common.reset_sort')"
                    data-test="people-sort-reset"
                    @click.stop="clearSort"
                  >×</button>
                  <span v-else class="sr-only">{{ t('payroll.people.columns.detail') }}</span>
                </th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <template v-for="person in people" :key="person.id">
                <!--
                  Celý řádek otevírá kartu. Je to skutečný <a> roztažený přes
                  řádek (`absolute inset-0`), ne posluchač na <tr> — prostřední
                  klik i Ctrl+klik tak otevřou kartu na novém panelu.

                  Overlay leží POD obsahem (z-0 vs. `relative z-10` na jménu a
                  na sloupci akcí): kdyby ležel nad ním, nešel by v řádku označit
                  text a rychlé akce by přestaly reagovat. Klikací tak zůstává
                  celá plocha řádku kromě samotného jména (které je odkaz samo)
                  a tlačítek.
                -->
                <tr class="relative align-top transition-colors hover:bg-neutral-50">
                  <template v-for="column in visibleColumns" :key="column.key">
                  <td v-if="column.key === 'last_name'" class="px-4 py-3">
                    <RouterLink
                      :to="personLink(person)"
                      class="absolute inset-0 z-0"
                      tabindex="-1"
                      aria-hidden="true"
                      :data-test="`person-row-link-${person.id}`"
                    />
                    <span class="relative z-10 inline-block">
                      <RouterLink
                        :to="personLink(person)"
                        class="font-medium text-neutral-900 hover:underline"
                        :data-test="`person-name-link-${person.id}`"
                      >{{ personLastName(person) }}</RouterLink>
                      <span
                        v-if="personCodeLabel(person) !== '' && !tbl.isVisible('personal_number')"
                        class="mt-0.5 block text-xs text-neutral-500"
                        :title="t('payroll.people.person_code')"
                        :data-test="`person-code-${person.id}`"
                      >
                        {{ personCodeLabel(person) }}
                      </span>
                    </span>
                    <p
                      v-if="personNextGap(person) !== null"
                      class="relative z-10 mt-1 max-w-sm text-xs leading-snug text-warning-700"
                      :data-test="`person-next-step-${person.id}`"
                    >{{ nextStepLabel(person) }}</p>
                  </td>
                  <td v-else-if="column.key === 'first_name'" class="px-4 py-3 text-neutral-900" :data-test="`person-first-name-${person.id}`">{{ personFirstName(person) }}</td>
                  <td v-else-if="column.key === 'full_name'" class="px-4 py-3 text-neutral-700">{{ person.full_name }}</td>
                  <td v-else-if="column.key === 'personal_number'" class="px-4 py-3 whitespace-nowrap text-neutral-700">{{ person.employment_refs.map(item => employmentCodeLabel(item.code)).filter(code => code !== '').join(', ') }}</td>
                  <td v-else-if="column.key === 'start_date'" class="px-4 py-3 whitespace-nowrap text-neutral-700">{{ person.start_date ? formatDate(person.start_date) : '' }}</td>
                  <td v-else-if="column.key === 'end_date'" class="px-4 py-3 whitespace-nowrap text-neutral-700">{{ person.end_date ? formatDate(person.end_date) : '' }}</td>
                  <td v-else-if="column.key === 'birth_date'" class="px-4 py-3 whitespace-nowrap text-neutral-700">{{ person.birth_date ? formatDate(person.birth_date) : '' }}</td>
                  <td v-else-if="column.key === 'position'" class="px-4 py-3 text-neutral-700" :title="person.cz_isco_code ?? undefined">{{ person.position_label ?? person.cz_isco_code ?? '' }}</td>
                  <td v-else-if="column.key === 'email'" class="relative z-10 px-4 py-3 text-neutral-700">
                    <a v-if="person.contacts?.email" :href="`mailto:${person.contacts.email}`" class="hover:underline">{{ person.contacts.email }}</a>
                  </td>
                  <td v-else-if="column.key === 'phone'" class="relative z-10 px-4 py-3 whitespace-nowrap text-neutral-700">
                    <a v-if="person.contacts?.phone" :href="`tel:${person.contacts.phone.replace(/\s+/g, '')}`" class="hover:underline">{{ person.contacts.phone }}</a>
                  </td>
                  <td v-else-if="column.key === 'status'" class="px-4 py-3">
                    <div class="flex flex-wrap gap-1.5">
                      <span class="rounded-full px-2 py-1 text-xs font-medium" :class="person.is_active ? 'bg-success-50 text-success-600' : 'bg-neutral-100 text-neutral-600'">{{ statusLabel(person.is_active) }}</span>
                      <!--
                        Značka je klikací a vede na to místo na kartě, ne jen
                        na kartu. Odkaz „někam sem" je pro uživatele totéž jako
                        žádný odkaz — pořád musí hledat.
                      -->
                      <PersonDataGapBadge
                        class="relative z-10"
                        :gaps="personGaps(person)"
                        :counts="person.data_gap_counts ?? null"
                        :test-id="`person-data-gap-${person.id}`"
                        @open="gap => openDataGap(person.id, gap)"
                      />
                      <DppAnnualHoursBadge
                        v-if="person.dpp_annual_hours"
                        class="relative z-10"
                        :hours="person.dpp_annual_hours"
                        :test-id="`person-dpp-hours-${person.id}`"
                      />
                    </div>
                  </td>
                  <td v-else-if="column.key === 'relations'" class="px-4 py-3 text-neutral-600">{{ person.relation_types.map(relationLabel).join(', ') }}</td>
                  <td v-else-if="column.key === 'count'" class="px-4 py-3 text-right text-neutral-700">{{ person.employment_count }}</td>
                  </template>
                  <!--
                    Karta zůstává hlavní akcí; vedle ní jsou tři nejčastější
                    agendy jako ikona a zbytek pod „…". Ikony schválně: popisky
                    („Docházka a směny", „Nepřítomnosti", …) by sloupec roztáhly
                    tak, že by tabulka na notebooku začala scrollovat do stran.
                    Popisek nese `aria-label` i tooltip, takže o něj nepřijde ani
                    čtečka, ani myš.
                  -->
                  <td class="relative z-10 px-4 py-3">
                    <div class="flex flex-wrap items-center justify-end gap-2">
                      <button :class="btnOutline(personNextGap(person) !== null ? 'warning' : 'neutral')" :aria-expanded="expandedId === person.id" :data-test="`edit-employee-${person.id}`" @click="toggleDetail(person)">
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                          <path :d="personNextGap(person) !== null ? ICONS.edit : ICONS.user" />
                        </svg>
                        {{ nextStepActionLabel(person) }}
                      </button>
                      <RowActionsMenu
                        :actions="quickActions(person)"
                        :inline-count="3"
                        icon-only
                        :menu-label="t('payroll.people.quick_actions.more')"
                        :data-test="`person-quick-actions-${person.id}`"
                      />
                    </div>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
          </div>
        </div>

        <div class="space-y-3 p-4 md:hidden">
          <article v-for="person in people" :key="person.id" class="min-w-0 overflow-hidden rounded-lg border border-neutral-200 p-4">
            <!--
              Na mobilu se karta NEROZTAHUJE do klikacího cíle: prst by na malé
              ploše trefil odkaz místo rychlé akce. Odkaz je jen na jméně, kde
              ho uživatel čeká, a pod ním osobní číslo pro rozlišení jmenovců.
            -->
            <div class="flex flex-wrap items-start justify-between gap-2">
              <h2 class="min-w-0 font-semibold text-neutral-900">
                <RouterLink :to="personLink(person)" class="hover:underline" :data-test="`person-name-link-mobile-${person.id}`">{{ person.full_name }}</RouterLink>
                <span
                  v-if="personCodeLabel(person) !== ''"
                  class="mt-0.5 block text-xs font-normal text-neutral-500"
                  :data-test="`person-code-mobile-${person.id}`"
                >
                  {{ personCodeLabel(person) }}
                </span>
              </h2>
              <div class="flex flex-wrap gap-1.5">
                <span class="rounded-full px-2 py-1 text-xs font-medium" :class="person.is_active ? 'bg-success-50 text-success-600' : 'bg-neutral-100 text-neutral-600'">{{ statusLabel(person.is_active) }}</span>
                <PersonDataGapBadge
                  :gaps="personGaps(person)"
                  :counts="person.data_gap_counts ?? null"
                  :test-id="`person-data-gap-mobile-${person.id}`"
                  @open="gap => openDataGap(person.id, gap)"
                />
                <DppAnnualHoursBadge
                  v-if="person.dpp_annual_hours"
                  :hours="person.dpp_annual_hours"
                  :test-id="`person-dpp-hours-mobile-${person.id}`"
                />
              </div>
            </div>
            <dl class="mt-3 space-y-2 text-sm">
              <div><dt class="text-xs text-neutral-500">{{ t('payroll.people.columns.relations') }}</dt><dd class="mt-0.5 text-neutral-800">{{ person.relation_types.map(relationLabel).join(', ') }}</dd></div>
              <div><dt class="text-xs text-neutral-500">{{ t('payroll.people.columns.count') }}</dt><dd class="mt-0.5 text-neutral-800">{{ person.employment_count }}</dd></div>
            </dl>
            <p
              v-if="personNextGap(person) !== null"
              class="mt-3 rounded-md bg-warning-50 px-3 py-2 text-xs leading-snug text-warning-700"
              :data-test="`person-next-step-${person.id}`"
            >{{ nextStepLabel(person) }}</p>
            <!--
              Na mobilu se akce nesmí uříznout ani schovat za vodorovný scroll:
              řádek se proto zalamuje (`flex-wrap`) a v „…" zůstává celý zbytek
              katalogu. Tři ikonová tlačítka + „…" se vejdou i na nejužší
              obrazovku vedle „Otevřít kartu".
            -->
            <div class="mt-4 flex flex-wrap items-center gap-2">
              <button :class="btnOutline(personNextGap(person) !== null ? 'warning' : 'neutral')" :aria-expanded="expandedId === person.id" :data-test="`edit-employee-${person.id}`" @click="toggleDetail(person)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path :d="personNextGap(person) !== null ? ICONS.edit : ICONS.user" />
                </svg>
                {{ nextStepActionLabel(person) }}
              </button>
              <RowActionsMenu
                :actions="quickActions(person)"
                :inline-count="3"
                icon-only
                :menu-label="t('payroll.people.quick_actions.more')"
                :data-test="`person-quick-actions-mobile-${person.id}`"
              />
            </div>
          </article>
        </div>

        <PaginationBar
          data-testid="payroll-people-pagination"
          embedded
          :page="currentPage"
          :per-page="pageSize"
          :total="total"
          @update:page="goToPage"
        />
      </template>
    </section>

    <!--
      Dialog „do kterého vztahu to patří" se otevírá JEN u osoby, která jich má
      víc. U jednoho vztahu je akce obyčejný odkaz, takže běžný případ nestojí
      klik navíc — a tady je ptaní se nutné, ne obtěžování: docházka zapsaná pod
      špatný vztah skončí ve špatné mzdě.
    -->
    <Modal
      v-if="agendaPicker"
      :title="t('payroll.people.quick_actions.pick_title', { agenda: t(payrollAgendaLabelKey(agendaPicker.agenda.key)) })"
      width-class="max-w-md"
      @close="agendaPicker = null"
    >
      <p class="text-sm text-neutral-600" data-test="agenda-picker-hint">
        {{ t('payroll.people.quick_actions.pick_hint', { name: agendaPicker.person.full_name }) }}
      </p>
      <ul class="mt-3 space-y-2" data-test="agenda-picker">
        <li v-for="employment in agendaPickerEmployments" :key="employment.id">
          <button
            type="button"
            class="flex w-full cursor-pointer items-center justify-between gap-3 rounded-lg border border-neutral-200 px-3 py-2 text-left text-sm hover:border-payroll-500/60 hover:bg-payroll-50"
            :data-test="`agenda-picker-${employment.id}`"
            @click="chooseAgendaEmployment(employment)"
          >
            <span class="min-w-0 text-neutral-800">{{ employmentPickerLabel(employment) }}</span>
            <span v-if="employment.is_primary" class="shrink-0 rounded-full bg-success-50 px-2 py-1 text-xs font-medium text-success-700">
              {{ t('payroll.people.primary') }}
            </span>
          </button>
        </li>
      </ul>
    </Modal>

  </div>
</template>
