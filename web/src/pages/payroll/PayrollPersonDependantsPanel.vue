<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import {
  payrollApi,
  type PayrollDependant,
  type PayrollDependantClaim,
  type PayrollDependantClaimPayload,
  type PayrollDependantCaregiverStatus,
  type PayrollDependantClaimReason,
  type PayrollDependantCreditStatus,
  type PayrollDependantPayload,
  type PayrollDependantRelation,
  type PayrollDependantsResponse,
} from '@/api/payroll'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { useToast } from '@/composables/useToast'
import ColumnPicker from '@/components/ui/ColumnPicker.vue'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import { useTablePrefs, type ColumnDef } from '@/composables/useTablePrefs'
import DateInput from '@/components/ui/DateInput.vue'
import { formatDate } from '@/composables/useFormat'
import { usePersonCardSaveSection } from './personCardSave'

const props = defineProps<{
  personId: number
  canWrite: boolean
  employmentStartsOn?: string | null
}>()

const { t } = useI18n()
const toast = useToast()

const RELATIONS: PayrollDependantRelation[] = [
  'child_own',
  'child_adopted',
  'child_in_care',
  'child_of_spouse',
  'grandchild',
  'spouse',
  'partner',
]
const CLAIM_REASONS: PayrollDependantClaimReason[] = [
  'own_household',
  'shared_custody',
  'adoption',
  'foster_care',
  'study_start',
  'study_continues',
  'other',
]
/** Důvody, které otevírají už měsíc začátku vyživování (§ 35c odst. 10 ZDP), pár k ChildCreditClaimWindow. */
const START_EVENT_REASONS: PayrollDependantClaimReason[] = ['adoption', 'foster_care', 'study_start']
const CREDIT_STATUSES: PayrollDependantCreditStatus[] = ['claimed', 'claimed_by_other']

const loading = ref(true)
const saving = ref(false)
const errorMessage = ref('')
const data = ref<PayrollDependantsResponse | null>(null)
const expandedId = ref<number | null>(null)
const editor = ref<'dependant' | 'claim' | null>(null)
const editorSection = ref<HTMLElement | null>(null)
const editingDependantId = ref<number | null>(null)
const editingClaimId = ref<number | null>(null)

const dependantForm = reactive({
  relation: 'child_own' as PayrollDependantRelation,
  full_name: '',
  given_name: '',
  family_name: '',
  birth_date: '',
  birth_number: '',
  ztp_p: false,
  ztp_p_granted_on: '',
  student: false,
  existence_from: '',
  existence_to: '',
  note: '',
  row_version: 0,
})

const claimForm = reactive({
  child_order: 1,
  credit_status: 'claimed' as PayrollDependantCreditStatus,
  claim_reason: 'own_household' as PayrollDependantClaimReason,
  evidence_status: 'verified' as 'verified' | 'unverified',
  evidence_reference: '',
  shared_household_confirmed: true,
  other_claimant_excluded: true,
  other_household_caregiver_status: 'unknown' as PayrollDependantCaregiverStatus,
  other_caregiver_given_name: '',
  other_caregiver_family_name: '',
  other_caregiver_birth_date: '',
  other_caregiver_birth_number: '',
  other_caregiver_birth_number_masked: '',
  ztp_p: false,
  effective_from: '',
  effective_to: '',
  row_version: 0,
})

const dependants = computed(() => data.value?.dependants ?? [])
const frozenThrough = computed(() => data.value?.frozen_through ?? null)
const relationOptions = computed(() => RELATIONS.map(value => ({
  value,
  label: t(`payroll.people.dependants.relations.${value}`),
})))
const reasonOptions = computed(() => CLAIM_REASONS.map(value => ({
  value,
  label: t(`payroll.people.dependants.reasons.${value}`),
})))
const evidenceOptions = computed<{ value: 'verified' | 'unverified'; label: string }[]>(() => ([
  { value: 'verified', label: t('payroll.people.dependants.evidence.verified') },
  { value: 'unverified', label: t('payroll.people.dependants.evidence.unverified') },
]))
const caregiverOptions = computed<{ value: PayrollDependantCaregiverStatus; label: string }[]>(() => ([
  { value: 'unknown', label: t('payroll.people.dependants.caregiver.unknown') },
  { value: 'none', label: t('payroll.people.dependants.caregiver.none') },
  { value: 'present', label: t('payroll.people.dependants.caregiver.present') },
]))
const editingDependant = computed(() =>
  dependants.value.find(item => item.id === editingDependantId.value) ?? null)
const claimedByOther = computed(() => claimForm.credit_status === 'claimed_by_other')
const claimEarliestFrom = computed(() => editingDependant.value === null
  ? null
  : earliestClaimFrom(editingDependant.value, claimForm.claim_reason))
const claimLatestTo = computed(() => editingDependant.value === null
  ? null
  : latestClaimTo(editingDependant.value))
const claimFromTooEarly = computed(() => claimEarliestFrom.value !== null
  && claimForm.effective_from !== ''
  && claimForm.effective_from < claimEarliestFrom.value)
const claimToTooLate = computed(() => claimLatestTo.value !== null
  && (claimForm.effective_to === '' || claimForm.effective_to > claimLatestTo.value))
/*
 * Dvojnásobek ZTP/P náleží od prvního měsíce, na jehož počátku průkaz platil.
 * Server nárok zadaný dřív při založení sám rozdělí; formulář to jen předem
 * říká, aby účetní nebyla překvapená dvěma řádky.
 */
const claimZtpPDoubleFrom = computed(() => editingDependant.value?.ztp_p_double_from ?? null)
const claimZtpPSplits = computed(() => claimForm.ztp_p
  && claimZtpPDoubleFrom.value !== null
  && claimForm.effective_from !== ''
  && claimForm.effective_from < claimZtpPDoubleFrom.value)
/*
 * Den přiznání je povinný u nově označeného držitele průkazu. U staršího
 * záznamu, který ZTP/P nesl už dřív, se jen doporučí — jinak by nešlo opravit
 * ani jméno dítěte, dokud někdo nedohledá rozhodnutí.
 */
const ztpPGrantMissing = computed(() => dependantForm.ztp_p
  && dependantForm.ztp_p_granted_on === ''
  && !(editingDependant.value?.ztp_p ?? false))

const listActions = computed<ActionItem[]>(() => [{
  key: 'add-dependant',
  label: t('payroll.people.dependants.add'),
  icon: 'plus',
  tier: 'primary',
  variant: 'primary',
  show: props.canWrite,
  disabled: saving.value,
  run: () => openDependantEditor(null),
}])

const labelClass = 'block text-xs text-neutral-600'
const inputClass = 'mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm'

const COLUMNS: ColumnDef[] = [
  { key: 'person', labelKey: 'payroll.people.dependants.columns.person', required: true },
  { key: 'relation', labelKey: 'payroll.people.dependants.columns.relation' },
  { key: 'birth_number', labelKey: 'payroll.people.dependants.columns.birth_number', defaultHidden: true },
  { key: 'existence', labelKey: 'payroll.people.dependants.columns.existence' },
  { key: 'claims', labelKey: 'payroll.people.dependants.columns.claims' },
  { key: 'actions', labelKey: 'common.actions', required: true },
]
const tbl = useTablePrefs('payroll-person-dependants', COLUMNS)
const detailColspan = computed(() => COLUMNS.filter(column => tbl.isVisible(column.key)).length)

onMounted(load)
watch(() => props.personId, load)

/*
 * Dítě je vyživované ode dne narození — vypisovat totéž datum podruhé je jen
 * práce navíc a další pole, na kterém se dá zaseknout. Přednastaví se jen
 * u nového záznamu a jen dokud je pole prázdné; uživatel ho přepíše (u dítěte
 * převzatého do péče je začátek jiný).
 */
watch(() => dependantForm.birth_date, (birthDate) => {
  if (editingDependantId.value !== null) return
  if (birthDate !== '' && dependantForm.existence_from === '') {
    dependantForm.existence_from = birthDate
  }
})

async function load(): Promise<void> {
  loading.value = true
  errorMessage.value = ''
  try {
    data.value = await payrollApi.personDependants(props.personId)
  } catch (error) {
    data.value = null
    errorMessage.value = apiErrorMessage(error, t('payroll.people.dependants.load_failed'))
  } finally {
    loading.value = false
  }
}

function toggleDetail(id: number): void {
  expandedId.value = expandedId.value === id ? null : id
}

function scrollEditorIntoView(): void {
  void nextTick(() => editorSection.value?.scrollIntoView?.({ behavior: 'smooth', block: 'start' }))
}

function openDependantEditor(dependant: PayrollDependant | null): void {
  errorMessage.value = ''
  editor.value = 'dependant'
  editingClaimId.value = null
  editingDependantId.value = dependant?.id ?? null
  dependantForm.relation = dependant?.relation ?? 'child_own'
  dependantForm.full_name = dependant?.full_name ?? ''
  dependantForm.given_name = dependant?.given_name ?? ''
  dependantForm.family_name = dependant?.family_name ?? ''
  dependantForm.birth_date = dependant?.birth_date ?? ''
  dependantForm.birth_number = ''
  dependantForm.ztp_p = dependant?.ztp_p ?? false
  dependantForm.ztp_p_granted_on = dependant?.ztp_p_granted_on ?? ''
  dependantForm.student = dependant?.student ?? false
  dependantForm.existence_from = dependant?.existence_from ?? ''
  dependantForm.existence_to = dependant?.existence_to ?? ''
  dependantForm.note = dependant?.note ?? ''
  dependantForm.row_version = dependant?.row_version ?? 0
  editorBaseline.value = editorFingerprint()
  scrollEditorIntoView()
}

function openClaimEditor(dependant: PayrollDependant, claim: PayrollDependantClaim | null): void {
  errorMessage.value = ''
  editor.value = 'claim'
  editingDependantId.value = dependant.id
  editingClaimId.value = claim?.id ?? null
  claimForm.child_order = claim?.child_order ?? nextOrder()
  claimForm.credit_status = claim?.credit_status ?? 'claimed'
  claimForm.claim_reason = claim?.claim_reason ?? defaultReason(dependant)
  claimForm.evidence_status = claim?.evidence_status ?? 'verified'
  claimForm.evidence_reference = claim?.evidence_reference ?? ''
  claimForm.shared_household_confirmed = claim?.shared_household_confirmed ?? true
  claimForm.other_claimant_excluded = claim?.other_claimant_excluded ?? true
  claimForm.other_household_caregiver_status = claim?.other_household_caregiver_status ?? 'unknown'
  claimForm.other_caregiver_given_name = claim?.other_caregiver_given_name ?? ''
  claimForm.other_caregiver_family_name = claim?.other_caregiver_family_name ?? ''
  claimForm.other_caregiver_birth_date = claim?.other_caregiver_birth_date ?? ''
  claimForm.other_caregiver_birth_number = ''
  claimForm.other_caregiver_birth_number_masked = claim?.other_caregiver_birth_number_masked ?? ''
  claimForm.ztp_p = claim?.ztp_p ?? dependant.ztp_p
  claimForm.effective_from = claim?.effective_from ?? defaultClaimFrom(dependant, claimForm.claim_reason)
  claimForm.effective_to = claim?.effective_to ?? latestClaimTo(dependant) ?? ''
  claimForm.row_version = claim?.row_version ?? 0
  editorBaseline.value = editorFingerprint()
  scrollEditorIntoView()
}

/*
 * Dítě „N": pořadí v domácnosti drží, zvýhodnění uplatňuje jiná osoba. Takový
 * nárok nemůže tvrdit „nikdo jiný neuplatňuje" a musí tu osobu jmenovat
 * (JMHZ 10453 = ANO), proto se odpovědi při přepnutí nastaví samy. Záměrně
 * jen při přepnutí uživatelem, ne přes `watch` — ten by při otevření
 * uloženého nároku přepsal jeho načtené hodnoty.
 */
function setCreditStatus(status: PayrollDependantCreditStatus): void {
  if (claimForm.credit_status === status) return
  claimForm.credit_status = status
  if (status === 'claimed_by_other') {
    claimForm.other_claimant_excluded = false
    claimForm.shared_household_confirmed = true
    claimForm.other_household_caregiver_status = 'present'
  } else {
    claimForm.other_claimant_excluded = true
  }
}

/*
 * Rozepsaná vyživovaná osoba nebo nárok se na kartě osoby ukládá společnou
 * lištou; otisk formuláře se bere při otevření editoru.
 */
const editorBaseline = ref('')
function editorFingerprint(): string {
  return JSON.stringify(editor.value === 'claim' ? claimForm : dependantForm)
}
const { managed } = usePersonCardSaveSection({
  key: 'advanced_profile',
  label: () => t(editor.value === 'claim'
    ? 'payroll.people.card_save.dependant_claim'
    : 'payroll.people.card_save.dependant'),
  // Nový záznam je rozdělaná práce hned: nárok přichází předvyplněný a často
  // se jen potvrdí, takže „nic se nezměnilo" by ho nešlo uložit.
  dirty: () => editor.value !== null && (
    (editor.value === 'claim' ? editingClaimId.value : editingDependantId.value) === null
    || editorFingerprint() !== editorBaseline.value
  ),
  save,
  discard: closeEditor,
})

function closeEditor(): void {
  editor.value = null
  editingDependantId.value = null
  editingClaimId.value = null
  errorMessage.value = ''
}

function nextOrder(): number {
  const used = new Set<number>()
  for (const dependant of dependants.value) {
    for (const claim of dependant.claims) {
      if (claim.superseded_by_id === null && claim.effective_to === null) {
        used.add(claim.child_order)
      }
    }
  }
  let order = 1
  while (used.has(order)) order += 1
  return order
}

function monthStart(date: string): string {
  return date === '' ? '' : `${date.slice(0, 7)}-01`
}

function monthEnd(date: string): string {
  const [year, month] = date.slice(0, 7).split('-').map(Number)
  const day = new Date(Date.UTC(year, month, 0)).getUTCDate()
  return `${date.slice(0, 7)}-${String(day).padStart(2, '0')}`
}

function nextMonthStart(date: string): string {
  const [year, month] = date.slice(0, 7).split('-').map(Number)
  return month === 12
    ? `${year + 1}-01-01`
    : `${year}-${String(month + 1).padStart(2, '0')}-01`
}

/*
 * § 35c odst. 10 ZDP: měsíc patří do nároku, když na jeho počátku byly splněny
 * podmínky, a už v měsíci narození, osvojení, převzetí do péče nebo zahájení
 * studia. Měsíc, ve kterém vyživování skončí, patří do nároku celý. Server drží
 * totéž pravidlo (ChildCreditClaimWindow); tady slouží k předvyplnění a nápovědě.
 */
function earliestClaimFrom(dependant: PayrollDependant, reason: PayrollDependantClaimReason): string {
  const start = monthStart(dependant.existence_from)
  if (dependant.existence_from === start
    || dependant.existence_from.slice(0, 7) === dependant.birth_date.slice(0, 7)
    || START_EVENT_REASONS.includes(reason)) {
    return start
  }
  return nextMonthStart(start)
}

function defaultClaimFrom(dependant: PayrollDependant, reason: PayrollDependantClaimReason): string {
  const earliest = earliestClaimFrom(dependant, reason)
  const employment = monthStart(props.employmentStartsOn ?? '')
  return employment > earliest ? employment : earliest
}

function latestClaimTo(dependant: PayrollDependant): string | null {
  return dependant.existence_to === null ? null : monthEnd(dependant.existence_to)
}

function defaultReason(dependant: PayrollDependant): PayrollDependantClaimReason {
  if (dependant.relation === 'child_adopted') return 'adoption'
  if (dependant.relation === 'child_in_care') return 'foster_care'
  return 'own_household'
}

function dependantPayload(): PayrollDependantPayload {
  const payload: PayrollDependantPayload = {
    relation: dependantForm.relation,
    full_name: dependantForm.full_name.trim(),
    given_name: dependantForm.given_name.trim() || null,
    family_name: dependantForm.family_name.trim() || null,
    birth_date: dependantForm.birth_date,
    ztp_p: dependantForm.ztp_p,
    ztp_p_granted_on: dependantForm.ztp_p && dependantForm.ztp_p_granted_on !== ''
      ? dependantForm.ztp_p_granted_on
      : null,
    student: dependantForm.student,
    existence_from: dependantForm.existence_from,
    existence_to: dependantForm.existence_to === '' ? null : dependantForm.existence_to,
    note: dependantForm.note.trim() === '' ? null : dependantForm.note.trim(),
  }
  if (dependantForm.birth_number.trim() !== '') {
    payload.birth_number = dependantForm.birth_number.trim()
  }
  if (editingDependantId.value !== null) {
    payload.row_version = dependantForm.row_version
  }
  return payload
}

function claimPayload(): PayrollDependantClaimPayload {
  const payload: PayrollDependantClaimPayload = {
    child_order: Number(claimForm.child_order),
    credit_status: claimForm.credit_status,
    claim_reason: claimForm.claim_reason,
    evidence_status: claimForm.evidence_status,
    evidence_reference: claimForm.evidence_status === 'verified'
      ? claimForm.evidence_reference.trim() || null
      : null,
    shared_household_confirmed: claimForm.shared_household_confirmed,
    other_claimant_excluded: claimedByOther.value ? false : claimForm.other_claimant_excluded,
    other_household_caregiver_status: claimForm.other_household_caregiver_status,
    other_caregiver_given_name: claimForm.other_household_caregiver_status === 'present'
      ? claimForm.other_caregiver_given_name.trim() || null
      : null,
    other_caregiver_family_name: claimForm.other_household_caregiver_status === 'present'
      ? claimForm.other_caregiver_family_name.trim() || null
      : null,
    other_caregiver_birth_date: claimForm.other_household_caregiver_status === 'present'
      ? claimForm.other_caregiver_birth_date || null
      : null,
    other_caregiver_birth_number: claimForm.other_household_caregiver_status === 'present'
      ? claimForm.other_caregiver_birth_number.trim() || null
      : null,
    // U dítěte „N" se dvojnásobek neuplatňuje; ZTP/P se jen převezme z karty
    // dítěte, protože ho měsíční hlášení u každého dítěte uvádí (10439).
    ztp_p: claimedByOther.value ? (editingDependant.value?.ztp_p ?? false) : claimForm.ztp_p,
    effective_from: claimForm.effective_from,
    effective_to: claimForm.effective_to === '' ? null : claimForm.effective_to,
  }
  if (editingClaimId.value !== null) {
    payload.row_version = claimForm.row_version
  }
  return payload
}

async function save(): Promise<boolean> {
  if (!props.canWrite || saving.value) return false
  if (editor.value === 'dependant' && ztpPGrantMissing.value) {
    errorMessage.value = t('payroll.people.dependants.ztp_p_grant.required')
    return false
  }
  saving.value = true
  errorMessage.value = ''
  try {
    if (editor.value === 'dependant') {
      data.value = editingDependantId.value === null
        ? await payrollApi.createPersonDependant(props.personId, dependantPayload())
        : await payrollApi.savePersonDependant(
          props.personId,
          editingDependantId.value,
          dependantPayload(),
        )
    } else if (editor.value === 'claim' && editingDependantId.value !== null) {
      data.value = editingClaimId.value === null
        ? await payrollApi.createPersonDependantClaim(
          props.personId,
          editingDependantId.value,
          claimPayload(),
        )
        : await payrollApi.savePersonDependantClaim(
          props.personId,
          editingDependantId.value,
          editingClaimId.value,
          claimPayload(),
        )
    }
    toast.success(t('payroll.people.dependants.saved'))
    closeEditor()
    return true
  } catch (error) {
    errorMessage.value = apiErrorMessage(error, t('payroll.people.dependants.save_failed'))
    return false
  } finally {
    saving.value = false
  }
}

/**
 * Smazání vyživované osoby a nároku.
 *
 * Evidence uměla jen zakládat a měnit — osoba zapsaná u špatného zaměstnance
 * nebo nárok u špatného dítěte se z aplikace nedaly odstranit vůbec.
 * „Ukončit datem" to nenahrazuje: záznam zůstane v přehledu, drží pořadí dítěte
 * i rodné číslo. Co kryje schválená mzda, odmítne server větou.
 */
async function removeDependant(dependant: PayrollDependant): Promise<void> {
  if (!props.canWrite || saving.value) return
  saving.value = true
  errorMessage.value = ''
  try {
    data.value = await payrollApi.deletePersonDependant(
      props.personId,
      dependant.id,
      dependant.row_version,
    )
    toast.success(t('common.deleted'))
  } catch (error) {
    errorMessage.value = apiErrorMessage(error, t('common.delete_failed'))
  } finally {
    saving.value = false
  }
}

async function removeClaim(
  dependant: PayrollDependant,
  claim: PayrollDependantClaim,
): Promise<void> {
  if (!props.canWrite || saving.value) return
  saving.value = true
  errorMessage.value = ''
  try {
    data.value = await payrollApi.deletePersonDependantClaim(
      props.personId,
      dependant.id,
      claim.id,
      claim.row_version,
    )
    toast.success(t('common.deleted'))
  } catch (error) {
    errorMessage.value = apiErrorMessage(error, t('common.delete_failed'))
  } finally {
    saving.value = false
  }
}

function relationLabel(relation: PayrollDependantRelation): string {
  return t(`payroll.people.dependants.relations.${relation}`)
}

function blockerLabel(blocker: string): string {
  return t(`payroll.people.dependants.blockers.${blocker}`)
}

/**
 * Uplatňovaný nárok bez odpovědi, zda tytéž děti vyživuje i jiná osoba.
 * Uložit ho jde (odpověď nemusí být hned známá), ale měsíční hlášení se bez
 * ní nesestaví a po schválení mzdy stojí doplnění opravnou revizi běhu.
 */
function caregiverUndecided(claim: PayrollDependantClaim): boolean {
  return claim.credit_status !== 'claimed_by_other'
    && claim.superseded_by_id === null
    && claim.other_household_caregiver_status === 'unknown'
}

function needsClaim(dependant: PayrollDependant): boolean {
  return dependant.can_claim_monthly && dependant.claims.length === 0
}

function periodLabel(from: string, to: string | null): string {
  return to === null
    ? t('payroll.people.dependants.period_open', { from: formatDate(from) })
    : t('payroll.people.dependants.period_closed', { from: formatDate(from), to: formatDate(to) })
}

function claimOrderLabel(claim: PayrollDependantClaim): string {
  return claim.credit_status === 'claimed_by_other'
    ? t('payroll.people.dependants.order_claimed_by_other', { order: claim.child_order })
    : t('payroll.people.dependants.order', { order: claim.child_order })
}

function creditLabel(claim: PayrollDependantClaim): string {
  if (claim.credit_status === 'claimed_by_other') {
    return t('payroll.people.dependants.credit_claimed_by_other')
  }
  if (claim.credit.status !== 'calculated' || claim.credit.monthly_credit_minor_units === null) {
    return t('payroll.people.dependants.credit_manual_review')
  }
  return t('payroll.people.dependants.credit_monthly', {
    amount: (claim.credit.monthly_credit_minor_units / 100).toLocaleString('cs-CZ', {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    }),
  })
}
</script>

<template>
  <section class="rounded-xl border border-neutral-200 bg-surface shadow-sm" data-test="person-dependants">
    <header class="border-b border-neutral-200 px-4 py-4 sm:px-6">
      <h2 class="text-base font-semibold text-neutral-900">
        {{ t('payroll.people.dependants.title') }}
      </h2>
      <p class="mt-1 text-sm text-neutral-500">{{ t('payroll.people.dependants.subtitle') }}</p>
      <p v-if="frozenThrough" class="mt-2 text-xs text-neutral-500">
        {{ t('payroll.people.dependants.frozen_hint', { date: formatDate(frozenThrough) }) }}
      </p>
      <ActionBar v-if="listActions.some(action => action.show)" :actions="listActions" class="mt-3" />
    </header>

    <div v-if="loading" class="space-y-3 p-4 sm:p-6">
      <div v-for="index in 2" :key="index" class="h-16 animate-pulse rounded-lg bg-neutral-100" />
    </div>

    <p
      v-else-if="dependants.length === 0 && editor === null"
      class="p-6 text-sm text-neutral-500"
      data-test="dependants-empty"
    >
      {{ t('payroll.people.dependants.empty') }}
    </p>

    <template v-else-if="dependants.length > 0">
      <div data-layout="desktop" class="hidden md:block">
        <div class="mb-2 flex flex-wrap items-center justify-end gap-2">
          <ColumnPicker :ctrl="tbl" />
          <DensityToggle :ctrl="tbl" />
        </div>
        <div class="overflow-x-auto">
          <table v-column-labels="tbl" class="min-w-full divide-y divide-neutral-200 text-sm" :class="tbl.densityClass.value">
            <thead>
              <tr class="text-left text-xs uppercase tracking-wide text-neutral-500">
                <th v-if="tbl.isVisible('person')" class="px-4 py-3">{{ t('payroll.people.dependants.columns.person') }}</th>
                <th v-if="tbl.isVisible('relation')" class="px-4 py-3">{{ t('payroll.people.dependants.columns.relation') }}</th>
                <th v-if="tbl.isVisible('birth_number')" class="px-4 py-3">{{ t('payroll.people.dependants.columns.birth_number') }}</th>
                <th v-if="tbl.isVisible('existence')" class="px-4 py-3">{{ t('payroll.people.dependants.columns.existence') }}</th>
                <th v-if="tbl.isVisible('claims')" class="px-4 py-3 text-right">{{ t('payroll.people.dependants.columns.claims') }}</th>
                <th v-if="tbl.isVisible('actions')" class="px-4 py-3"><span class="sr-only">{{ t('common.actions') }}</span></th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <template v-for="dependant in dependants" :key="dependant.id">
                <tr class="align-top">
                  <td v-if="tbl.isVisible('person')" class="px-4 py-3 font-medium text-neutral-900">
                    {{ dependant.full_name }}
                    <span v-if="dependant.ztp_p" class="ml-2 rounded-full bg-warning-50 px-2 py-0.5 text-xs font-medium text-warning-700">ZTP/P</span>
                    <span v-if="dependant.student" class="ml-2 rounded-full bg-neutral-100 px-2 py-0.5 text-xs text-neutral-600">{{ t('payroll.people.dependants.student') }}</span>
                  </td>
                  <td v-if="tbl.isVisible('relation')" class="px-4 py-3 text-neutral-600">{{ relationLabel(dependant.relation) }}</td>
                  <td v-if="tbl.isVisible('birth_number')" class="px-4 py-3 text-neutral-600">{{ dependant.birth_number_masked ?? '—' }}</td>
                  <td v-if="tbl.isVisible('existence')" class="px-4 py-3 text-neutral-600">{{ periodLabel(dependant.existence_from, dependant.existence_to) }}</td>
                  <td v-if="tbl.isVisible('claims')" class="px-4 py-3 text-right text-neutral-700">
                    <span v-if="needsClaim(dependant)" class="rounded-full bg-warning-50 px-2 py-1 text-xs font-medium text-warning-700" :data-test="`no-claim-${dependant.id}`">{{ t('payroll.people.dependants.no_claim') }}</span>
                    <template v-else>{{ dependant.claims.length }}</template>
                  </td>
                  <td v-if="tbl.isVisible('actions')" class="px-4 py-3 text-right">
                    <div class="flex flex-wrap justify-end gap-2">
                      <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" :aria-expanded="expandedId === dependant.id" @click="toggleDetail(dependant.id)">
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.user" /></svg>
                        {{ t(expandedId === dependant.id ? 'payroll.people.dependants.hide' : 'payroll.people.dependants.show') }}
                      </button>
                    </div>
                  </td>
                </tr>
                <tr v-if="expandedId === dependant.id">
                  <td :colspan="detailColspan" class="bg-neutral-50 px-4 py-4">
                  <div class="space-y-3">
                    <div class="flex flex-wrap gap-2">
                      <button v-if="canWrite" type="button" :class="btnOutline('danger')" class="whitespace-nowrap" :disabled="saving" :data-test="`delete-dependant-${dependant.id}`" @click="removeDependant(dependant)">
                        {{ t('common.delete') }}
                      </button>
                      <button v-if="canWrite" type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" :data-test="`edit-dependant-${dependant.id}`" @click="openDependantEditor(dependant)">
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
                        {{ t('payroll.people.dependants.edit_person') }}
                      </button>
                      <button v-if="canWrite && dependant.can_claim_monthly" type="button" :class="btnFilled('primary')" class="whitespace-nowrap" :data-test="`add-claim-${dependant.id}`" @click="openClaimEditor(dependant, null)">
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
                        {{ t('payroll.people.dependants.add_claim') }}
                      </button>
                    </div>
                    <p v-if="!dependant.can_claim_monthly" class="rounded-lg border border-neutral-200 bg-surface p-3 text-sm text-neutral-600">
                      {{ t('payroll.people.dependants.spouse_annual_only') }}
                    </p>
                    <article
                      v-for="claim in dependant.claims"
                      :key="claim.id"
                      class="rounded-lg border border-neutral-200 bg-surface p-3"
                      :data-test="`claim-${claim.id}`"
                    >
                      <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0">
                          <p class="text-sm font-medium text-neutral-900">
                            {{ claimOrderLabel(claim) }}
                            <span v-if="claim.credit_status === 'claimed_by_other'" class="ml-2 rounded-full bg-neutral-100 px-2 py-0.5 text-xs font-medium text-neutral-600">N</span>
                            <span v-if="claim.ztp_p" class="ml-2 rounded-full bg-warning-50 px-2 py-0.5 text-xs font-medium text-warning-700">ZTP/P</span>
                          </p>
                          <p class="mt-0.5 text-xs text-neutral-500">{{ periodLabel(claim.effective_from, claim.effective_to) }}</p>
                          <p class="mt-0.5 text-xs text-neutral-600">{{ creditLabel(claim) }}</p>
                        </div>
                        <div class="flex flex-wrap justify-end gap-2">
                          <span v-if="claim.is_frozen" class="rounded-full bg-neutral-100 px-2 py-1 text-xs text-neutral-600">{{ t('payroll.people.dependants.frozen') }}</span>
                          <button v-if="canWrite && claim.superseded_by_id === null" type="button" :class="btnOutline('danger')" class="whitespace-nowrap" :disabled="saving" :data-test="`delete-claim-${claim.id}`" @click="removeClaim(dependant, claim)">
                            {{ t('common.delete') }}
                          </button>
                          <button v-if="canWrite && claim.superseded_by_id === null" type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" @click="openClaimEditor(dependant, claim)">
                            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
                            {{ t('payroll.people.dependants.edit_claim') }}
                          </button>
                        </div>
                      </div>
                      <p
                        v-if="caregiverUndecided(claim)"
                        class="mt-2 rounded-md bg-warning-50 px-2 py-1 text-xs text-warning-700"
                        :data-test="`claim-caregiver-undecided-${claim.id}`"
                      >
                        {{ t('payroll.people.dependants.form.other_household_caregiver_undecided') }}
                      </p>
                      <ul v-if="claim.blockers.length > 0" class="mt-2 space-y-1" :data-test="`claim-blockers-${claim.id}`">
                        <li v-for="blocker in claim.blockers" :key="blocker" class="rounded-md bg-warning-50 px-2 py-1 text-xs text-warning-700">
                          {{ blockerLabel(blocker) }}
                        </li>
                      </ul>
                      <p v-else class="mt-2 rounded-md bg-success-50 px-2 py-1 text-xs text-success-600">
                        {{ t('payroll.people.dependants.claim_ok') }}
                      </p>
                    </article>
                  </div>
                </td>
              </tr>
            </template>
            </tbody>
          </table>
        </div>
      </div>

      <div data-layout="mobile" class="space-y-3 p-4 md:hidden">
        <article
          v-for="dependant in dependants"
          :key="dependant.id"
          class="min-w-0 overflow-hidden rounded-lg border border-neutral-200 p-4"
        >
          <div class="flex flex-wrap items-start justify-between gap-2">
            <h3 class="min-w-0 break-words font-semibold text-neutral-900">{{ dependant.full_name }}</h3>
            <span v-if="dependant.ztp_p" class="rounded-full bg-warning-50 px-2 py-1 text-xs font-medium text-warning-700">ZTP/P</span>
            <span v-if="needsClaim(dependant)" class="rounded-full bg-warning-50 px-2 py-1 text-xs font-medium text-warning-700">{{ t('payroll.people.dependants.no_claim') }}</span>
          </div>
          <dl class="mt-3 space-y-2 text-sm">
            <div>
              <dt class="text-xs text-neutral-500">{{ t('payroll.people.dependants.columns.relation') }}</dt>
              <dd class="mt-0.5 break-words text-neutral-800">{{ relationLabel(dependant.relation) }}</dd>
            </div>
            <div>
              <dt class="text-xs text-neutral-500">{{ t('payroll.people.dependants.columns.birth_number') }}</dt>
              <dd class="mt-0.5 break-words text-neutral-800">{{ dependant.birth_number_masked ?? '—' }}</dd>
            </div>
            <div>
              <dt class="text-xs text-neutral-500">{{ t('payroll.people.dependants.columns.existence') }}</dt>
              <dd class="mt-0.5 break-words text-neutral-800">{{ periodLabel(dependant.existence_from, dependant.existence_to) }}</dd>
            </div>
          </dl>
          <div class="mt-3 flex flex-wrap gap-2">
            <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" @click="toggleDetail(dependant.id)">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.user" /></svg>
              {{ t(expandedId === dependant.id ? 'payroll.people.dependants.hide' : 'payroll.people.dependants.show') }}
            </button>
            <button v-if="canWrite" type="button" :class="btnOutline('danger')" class="whitespace-nowrap" :disabled="saving" @click="removeDependant(dependant)">
              {{ t('common.delete') }}
            </button>
            <button v-if="canWrite" type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" @click="openDependantEditor(dependant)">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
              {{ t('payroll.people.dependants.edit_person') }}
            </button>
            <button v-if="canWrite && dependant.can_claim_monthly" type="button" :class="btnFilled('primary')" class="whitespace-nowrap" @click="openClaimEditor(dependant, null)">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
              {{ t('payroll.people.dependants.add_claim') }}
            </button>
          </div>
          <div v-if="expandedId === dependant.id" class="mt-3 space-y-3 border-t border-neutral-200 pt-3">
            <p v-if="!dependant.can_claim_monthly" class="text-sm text-neutral-600">
              {{ t('payroll.people.dependants.spouse_annual_only') }}
            </p>
            <article v-for="claim in dependant.claims" :key="claim.id" class="min-w-0 rounded-lg border border-neutral-200 p-3">
              <p class="text-sm font-medium text-neutral-900">
                {{ claimOrderLabel(claim) }}
                <span v-if="claim.credit_status === 'claimed_by_other'" class="ml-2 rounded-full bg-neutral-100 px-2 py-0.5 text-xs font-medium text-neutral-600">N</span>
              </p>
              <p class="mt-0.5 break-words text-xs text-neutral-500">{{ periodLabel(claim.effective_from, claim.effective_to) }}</p>
              <p class="mt-0.5 break-words text-xs text-neutral-600">{{ creditLabel(claim) }}</p>
              <p v-if="caregiverUndecided(claim)" class="mt-2 break-words rounded-md bg-warning-50 px-2 py-1 text-xs text-warning-700">
                {{ t('payroll.people.dependants.form.other_household_caregiver_undecided') }}
              </p>
              <ul v-if="claim.blockers.length > 0" class="mt-2 space-y-1">
                <li v-for="blocker in claim.blockers" :key="blocker" class="break-words rounded-md bg-warning-50 px-2 py-1 text-xs text-warning-700">
                  {{ blockerLabel(blocker) }}
                </li>
              </ul>
              <button v-if="canWrite && claim.superseded_by_id === null" type="button" :class="btnOutline('danger')" class="mt-2 whitespace-nowrap" :disabled="saving" @click="removeClaim(dependant, claim)">
                {{ t('common.delete') }}
              </button>
              <button v-if="canWrite && claim.superseded_by_id === null" type="button" :class="btnOutline('neutral')" class="mt-2 whitespace-nowrap" @click="openClaimEditor(dependant, claim)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
                {{ t('payroll.people.dependants.edit_claim') }}
              </button>
            </article>
          </div>
        </article>
      </div>
    </template>

    <form
      v-if="editor !== null"
      ref="editorSection"
      class="scroll-mt-24 border-t border-neutral-200 p-4 sm:p-6"
      data-test="dependant-editor"
      @submit.prevent="save"
    >
      <h3 class="text-sm font-semibold text-neutral-900">
        {{ editor === 'dependant'
          ? t('payroll.people.dependants.form.person_title')
          : t('payroll.people.dependants.form.claim_title', { name: editingDependant?.full_name ?? '' }) }}
      </h3>

      <div v-if="editor === 'dependant'" class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <label :class="labelClass">
          {{ t('payroll.people.dependants.form.relation') }}
          <SearchableSelect v-model="dependantForm.relation" class="mt-1" :options="relationOptions" :clearable="false" accent="payroll" />
        </label>
        <label :class="labelClass">
          {{ t('payroll.people.dependants.form.full_name') }} <RequiredMark />
          <input v-model="dependantForm.full_name" required :class="inputClass" data-test="dependant-full-name">
        </label>
        <label :class="labelClass">
          {{ t('payroll.people.dependants.form.given_name') }}
          <input v-model="dependantForm.given_name" :class="inputClass" maxlength="100" data-test="dependant-given-name">
          <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.dependants.form.jmhz_name_hint') }}</span>
        </label>
        <label :class="labelClass">
          {{ t('payroll.people.dependants.form.family_name') }}
          <input v-model="dependantForm.family_name" :class="inputClass" maxlength="100" data-test="dependant-family-name">
        </label>
        <label :class="labelClass">
          {{ t('payroll.people.dependants.form.birth_date') }} <RequiredMark />
          <DateInput v-model="dependantForm.birth_date" required :class="inputClass" />
        </label>
        <label :class="labelClass">
          {{ t('payroll.people.dependants.form.birth_number') }}
          <input v-model="dependantForm.birth_number" :class="inputClass" :placeholder="t('payroll.people.dependants.form.birth_number_placeholder')" data-test="dependant-birth-number">
          <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.dependants.form.birth_number_hint') }}</span>
        </label>
        <label :class="labelClass">
          {{ t('payroll.people.dependants.form.existence_from') }} <RequiredMark />
          <DateInput v-model="dependantForm.existence_from" required :class="inputClass" />
          <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.dependants.event_month.existence_from_hint') }}</span>
        </label>
        <label :class="labelClass">
          {{ t('payroll.people.dependants.form.existence_to') }}
          <DateInput v-model="dependantForm.existence_to" :class="inputClass" />
          <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.dependants.event_month.existence_to_hint') }}</span>
        </label>
        <label class="flex items-center gap-2 text-sm text-neutral-700">
          <input v-model="dependantForm.ztp_p" type="checkbox" class="rounded border-neutral-300 text-payroll-600" data-test="dependant-ztp-p">
          {{ t('payroll.people.dependants.form.ztp_p') }}
        </label>
        <label v-if="dependantForm.ztp_p" :class="labelClass" data-test="dependant-ztp-p-granted">
          {{ t('payroll.people.dependants.ztp_p_grant.label') }} <RequiredMark v-if="!(editingDependant?.ztp_p ?? false)" />
          <DateInput v-model="dependantForm.ztp_p_granted_on" :class="inputClass" data-test="dependant-ztp-p-granted-on" />
          <span
            v-if="ztpPGrantMissing"
            class="mt-1 block rounded-md bg-warning-50 px-2 py-1 text-xs text-warning-700"
            data-test="dependant-ztp-p-granted-missing"
          >{{ t('payroll.people.dependants.ztp_p_grant.required') }}</span>
          <span v-else class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.dependants.ztp_p_grant.hint') }}</span>
        </label>
        <label class="flex items-center gap-2 text-sm text-neutral-700">
          <input v-model="dependantForm.student" type="checkbox" class="rounded border-neutral-300 text-payroll-600">
          {{ t('payroll.people.dependants.form.student') }}
        </label>
        <label :class="labelClass" class="sm:col-span-2 lg:col-span-3">
          {{ t('payroll.people.dependants.form.note') }}
          <input v-model="dependantForm.note" :class="inputClass">
        </label>
      </div>

      <div v-else class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <fieldset class="sm:col-span-2 lg:col-span-3" data-test="claim-credit-status">
          <legend :class="labelClass">{{ t('payroll.people.dependants.form.credit_status') }}</legend>
          <div class="mt-1 flex flex-wrap gap-x-6 gap-y-2">
            <label v-for="status in CREDIT_STATUSES" :key="status" class="flex items-center gap-2 text-sm text-neutral-700">
              <input
                type="radio"
                name="claim-credit-status"
                :value="status"
                :checked="claimForm.credit_status === status"
                class="border-neutral-300 text-payroll-600"
                :data-test="`claim-credit-status-${status}`"
                @change="setCreditStatus(status)"
              >
              {{ t(`payroll.people.dependants.credit_status.${status}`) }}
            </label>
          </div>
          <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.dependants.form.credit_status_hint') }}</span>
        </fieldset>
        <label :class="labelClass">
          {{ t('payroll.people.dependants.form.child_order') }} <RequiredMark />
          <input v-model.number="claimForm.child_order" required type="number" min="1" max="20" step="1" :class="inputClass" data-test="claim-order">
          <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.dependants.form.child_order_hint') }}</span>
        </label>
        <label :class="labelClass">
          {{ t('payroll.people.dependants.form.reason') }}
          <SearchableSelect v-model="claimForm.claim_reason" class="mt-1" :options="reasonOptions" :clearable="false" accent="payroll" />
        </label>
        <label :class="labelClass">
          {{ t('payroll.people.dependants.form.evidence_status') }}
          <SearchableSelect v-model="claimForm.evidence_status" class="mt-1" :options="evidenceOptions" :clearable="false" accent="payroll" />
        </label>
        <label :class="labelClass" class="sm:col-span-2">
          {{ t('payroll.people.dependants.form.evidence_reference') }}
          <input
            v-model="claimForm.evidence_reference"
            :class="inputClass"
            :disabled="claimForm.evidence_status !== 'verified'"
            :placeholder="t('payroll.people.dependants.form.evidence_reference_placeholder')"
            data-test="claim-evidence-reference"
          >
          <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.dependants.form.evidence_reference_hint') }}</span>
        </label>
        <label :class="labelClass">
          {{ t('payroll.people.dependants.form.effective_from') }} <RequiredMark />
          <DateInput v-model="claimForm.effective_from" required :class="inputClass" data-test="claim-effective-from" />
          <span
            v-if="claimFromTooEarly"
            class="mt-1 block rounded-md bg-warning-50 px-2 py-1 text-xs text-warning-700"
            data-test="claim-from-too-early"
          >{{ t('payroll.people.dependants.event_month.effective_from_too_early', { date: formatDate(claimEarliestFrom) }) }}</span>
          <span v-else-if="claimEarliestFrom" class="mt-1 block text-xs text-neutral-500" data-test="claim-from-hint">
            {{ t('payroll.people.dependants.event_month.effective_from_hint', { date: formatDate(claimEarliestFrom) }) }}
          </span>
        </label>
        <label :class="labelClass">
          {{ t('payroll.people.dependants.form.effective_to') }}
          <DateInput v-model="claimForm.effective_to" :class="inputClass" data-test="claim-effective-to" />
          <span
            v-if="claimToTooLate"
            class="mt-1 block rounded-md bg-warning-50 px-2 py-1 text-xs text-warning-700"
            data-test="claim-to-too-late"
          >{{ t('payroll.people.dependants.event_month.effective_to_too_late', { date: formatDate(claimLatestTo) }) }}</span>
          <span v-else-if="claimLatestTo" class="mt-1 block text-xs text-neutral-500">
            {{ t('payroll.people.dependants.event_month.effective_to_hint', { date: formatDate(claimLatestTo) }) }}
          </span>
          <span v-else class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.dependants.form.effective_to_hint') }}</span>
        </label>
        <label v-if="!claimedByOther" :class="labelClass">
          <span class="flex items-center gap-2 text-sm text-neutral-700">
            <input v-model="claimForm.ztp_p" type="checkbox" class="rounded border-neutral-300 text-payroll-600" data-test="claim-ztp-p">
            {{ t('payroll.people.dependants.form.claim_ztp_p') }}
          </span>
          <span
            v-if="claimZtpPSplits && editingClaimId === null"
            class="mt-1 block rounded-md bg-info-50 px-2 py-1 text-xs text-info-700"
            data-test="claim-ztp-p-split"
          >{{ t('payroll.people.dependants.ztp_p_grant.split', { date: formatDate(claimZtpPDoubleFrom) }) }}</span>
          <span
            v-else-if="claimZtpPSplits"
            class="mt-1 block rounded-md bg-warning-50 px-2 py-1 text-xs text-warning-700"
            data-test="claim-ztp-p-too-early"
          >{{ t('payroll.people.dependants.ztp_p_grant.too_early', { date: formatDate(claimZtpPDoubleFrom) }) }}</span>
          <span v-else-if="claimZtpPDoubleFrom" class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.dependants.ztp_p_grant.double_from', { date: formatDate(claimZtpPDoubleFrom) }) }}</span>
          <span v-else class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.dependants.event_month.ztp_p_hint') }}</span>
        </label>
        <label class="flex items-center gap-2 text-sm text-neutral-700">
          <input v-model="claimForm.shared_household_confirmed" type="checkbox" class="rounded border-neutral-300 text-payroll-600">
          {{ t('payroll.people.dependants.form.shared_household') }}
        </label>
        <label v-if="!claimedByOther" class="flex items-center gap-2 text-sm text-neutral-700">
          <input v-model="claimForm.other_claimant_excluded" type="checkbox" class="rounded border-neutral-300 text-payroll-600" data-test="claim-other-claimant-excluded">
          {{ t('payroll.people.dependants.form.other_claimant_excluded') }}
        </label>
        <label v-if="!claimedByOther" :class="labelClass">
          {{ t('payroll.people.dependants.form.other_household_caregiver') }}<RequiredMark />
          <SearchableSelect v-model="claimForm.other_household_caregiver_status" class="mt-1" :options="caregiverOptions" :clearable="false" accent="payroll" />
          <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.dependants.form.other_household_caregiver_hint') }}</span>
          <!--
            „Zatím nerozhodnuto" uložit jde, pole je ale povinné pro hlášení:
            bez upozornění se na to přišlo až u přípravy JMHZ po schválení mzdy.
          -->
          <span
            v-if="claimForm.other_household_caregiver_status === 'unknown'"
            class="mt-1 block rounded-md bg-warning-50 px-2 py-1 text-xs text-warning-700"
            data-test="claim-caregiver-undecided"
          >{{ t('payroll.people.dependants.form.other_household_caregiver_undecided') }}</span>
        </label>
        <p v-else class="text-xs text-neutral-500 sm:col-span-2 lg:col-span-3" data-test="claim-other-caregiver-required">
          {{ t('payroll.people.dependants.form.other_caregiver_required_hint') }}
        </p>
        <template v-if="claimForm.other_household_caregiver_status === 'present'">
          <label :class="labelClass">
            {{ t('payroll.people.dependants.form.other_caregiver_given_name') }}<RequiredMark />
            <input v-model="claimForm.other_caregiver_given_name" required maxlength="100" type="text" :class="inputClass" data-test="claim-caregiver-given-name">
          </label>
          <label :class="labelClass">
            {{ t('payroll.people.dependants.form.other_caregiver_family_name') }}<RequiredMark />
            <input v-model="claimForm.other_caregiver_family_name" required maxlength="100" type="text" :class="inputClass" data-test="claim-caregiver-family-name">
          </label>
          <label :class="labelClass">
            {{ t('payroll.people.dependants.form.other_caregiver_birth_date') }}<RequiredMark />
            <DateInput v-model="claimForm.other_caregiver_birth_date" required :class="inputClass" data-test="claim-caregiver-birth-date" />
          </label>
          <label :class="labelClass">
            {{ t('payroll.people.dependants.form.other_caregiver_birth_number') }}
            <input
              v-model="claimForm.other_caregiver_birth_number"
              :class="inputClass"
              :placeholder="claimForm.other_caregiver_birth_number_masked || t('payroll.people.dependants.form.birth_number_placeholder')"
              data-test="claim-caregiver-birth-number"
            >
            <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.people.dependants.form.other_caregiver_birth_number_hint') }}</span>
          </label>
        </template>
        <p class="text-xs text-neutral-500 sm:col-span-2 lg:col-span-3">
          {{ t('payroll.people.dependants.form.supersede_hint') }}
        </p>
      </div>

      <p
        v-if="errorMessage"
        class="mt-3 break-words rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
        role="alert"
        data-test="dependant-error"
      >
        {{ errorMessage }}
      </p>

      <div
        class="-mx-4 mt-4 flex flex-wrap justify-end gap-2 border-t border-neutral-200 bg-surface/95 px-4 py-3 sm:-mx-6 sm:px-6"
        :class="managed ? '' : 'sticky bottom-[var(--app-footer-height,0px)]'"
      >
        <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" @click="closeEditor">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
        <button v-if="!managed" type="submit" :class="btnFilled('primary')" class="whitespace-nowrap" :disabled="saving || !canWrite" data-test="save-dependant">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ t('common.save') }}
        </button>
      </div>
    </form>

    <p
      v-else-if="errorMessage"
      class="break-words border-t border-neutral-200 p-4 text-sm text-danger-700 sm:p-6"
      role="alert"
    >
      {{ errorMessage }}
    </p>
  </section>
</template>
