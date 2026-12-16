<script setup lang="ts">
/*
 * Záměr uplatňovat slevu na pojistném (OZUSPOJ).
 *
 * Obrazovka existuje proto, že sleva podle § 7a stojí na DVOU podáních a jen
 * jedno z nich je měsíční hlášení. Bez záměru doručeného ČSSZ (§ 7a odst. 5)
 * se sleva neuzná — a protože je kontrola 291 propustná, přijde to najevo až
 * z protokolu, kdy je pojistné odvedené ponížené a § 7c odst. 3 z rozdílu
 * dělá dluh.
 *
 * Panel proto nikdy netvrdí „hotovo" na základě toho, že se něco připravilo.
 * Sleva se ve výpočtu uplatní teprve u záměru ve stavu „přijato", kde je
 * zapsaný DEN DORUČENÍ z protokolu ČSSZ.
 *
 * Odesílání tady není: podání končí ve stavu „připraveno" a odeslání spouští
 * člověk ve Stavu odeslání — stejně jako u registrace a ELDP.
 */
import { computed, onMounted, ref, watch } from 'vue'
import { isAxiosError } from 'axios'
import { useI18n } from 'vue-i18n'
import { personalNumberLabel } from './employmentLifecycleUi'
import {
  payrollDiscountIntentsApi,
  type PayrollDiscountIntent,
  type PayrollDiscountIntentSubmissionKind,
} from '@/api/payrollDiscountIntents'
import {
  payrollApi,
  type PayrollEmployment,
  type PayrollRegzelEnvironment,
} from '@/api/payroll'
import { useAuthStore } from '@/stores/auth'
import PayrollPersonSearchSelect from '@/components/payroll/PayrollPersonSearchSelect.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import EnvironmentSwitch from '@/components/ui/EnvironmentSwitch.vue'
import { useSubmissionEnvironment } from '@/composables/useSubmissionEnvironment'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { formatDate } from '@/composables/useFormat'
import DateInput from '@/components/ui/DateInput.vue'
import { ozuspojRemediation, type SubmissionRemediation } from './payrollRemediation'

const { t } = useI18n()
const auth = useAuthStore()

const loading = ref(true)
const busyId = ref<number | null>(null)
const creating = ref(false)
const items = ref<PayrollDiscountIntent[]>([])
const employments = ref<PayrollEmployment[]>([])
const environment = defineModel<PayrollRegzelEnvironment>('environment', {
  default: 'production',
})
const { testAllowed: submissionTestAllowed } = useSubmissionEnvironment(environment)
const personId = ref<number | null>(null)
const employmentId = ref<number | null>(null)
const intentFrom = ref('')
const employeeInformedOn = ref('')
const acceptedOn = ref<Record<number, string>>({})
const endOn = ref<Record<number, string>>({})
const informedOn = ref<Record<number, string>>({})
const rejectionReason = ref<Record<number, string>>({})
const previewXml = ref<{ id: number, xml: string } | null>(null)
const error = ref('')
// Proklik na místo nápravy (důvod slevy, kód OSSZ, VS účtárny), zná-li ho kód chyby.
const errorRemediation = ref<SubmissionRemediation | null>(null)
const success = ref('')

const canWrite = computed(() => auth.canWrite('payroll.submissions'))
const employmentOptions = computed(() =>
  employments.value.map(employment => ({
    value: employment.id,
    label: employment.end_date
      ? `${personalNumberLabel(t, employment.code) || '—'} (${employment.start_date ?? '?'} – ${employment.end_date})`
      : `${personalNumberLabel(t, employment.code) || '—'} (${employment.start_date ?? '?'})`,
  })))
const canCreate = computed(() =>
  canWrite.value
  && !creating.value
  && employmentId.value !== null
  && intentFrom.value !== '')
/*
 * Přechodné pravidlo za 01–03/2026 se ukazuje jako samostatné varování nad
 * tabulkou, ne jako sloupec: kontroly 164, 290 a 333 ho u ČSSZ vyhodnotit
 * neumí (potřebují datum přijetí podání), takže jinak by uživatel nedostal
 * upozornění vůbec.
 */
const transitionalItems = computed(() =>
  items.value.filter(item => item.transitional_q1_2026))

function message(cause: unknown, fallback: string): string {
  if (isAxiosError(cause)) {
    const detail = cause.response?.data?.error?.message
    if (typeof detail === 'string' && detail !== '') {
      return detail
    }
  }
  return fallback
}

function remediationOf(cause: unknown, employment: number | null | undefined): SubmissionRemediation | null {
  const code = isAxiosError(cause) ? cause.response?.data?.error?.code : null
  return ozuspojRemediation(typeof code === 'string' ? code : null, employment)
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    items.value = await payrollDiscountIntentsApi.list(environment.value)
  } catch (cause) {
    error.value = message(cause, t('payroll.discountIntents.errors.loadFailed'))
  } finally {
    loading.value = false
  }
}

async function loadEmployments(id: number): Promise<void> {
  employments.value = []
  employmentId.value = null
  try {
    const person = await payrollApi.person(id)
    employments.value = person.employments
    if (employments.value.length === 1) {
      employmentId.value = employments.value[0].id
    }
  } catch (cause) {
    error.value = message(cause, t('payroll.discountIntents.errors.loadFailed'))
  }
}

async function run(action: () => Promise<unknown>, ok: string, employment: number | null = null): Promise<void> {
  error.value = ''
  errorRemediation.value = null
  success.value = ''
  try {
    await action()
    success.value = ok
    await load()
  } catch (cause) {
    error.value = message(cause, t('payroll.discountIntents.errors.actionFailed'))
    errorRemediation.value = remediationOf(cause, employment)
  }
}

async function create(): Promise<void> {
  if (employmentId.value === null) {
    return
  }
  creating.value = true
  await run(
    () => payrollDiscountIntentsApi.create(environment.value, {
      employment_id: employmentId.value as number,
      intent_from: intentFrom.value,
      employee_informed_on: employeeInformedOn.value || null,
    }),
    t('payroll.discountIntents.created'),
    employmentId.value,
  )
  creating.value = false
}

async function prepare(
  item: PayrollDiscountIntent,
  kind: PayrollDiscountIntentSubmissionKind,
): Promise<void> {
  busyId.value = item.id
  await run(
    () => payrollDiscountIntentsApi.prepare(item.id, environment.value, kind),
    t('payroll.discountIntents.prepared'),
    item.employment_id,
  )
  busyId.value = null
}

async function preview(
  item: PayrollDiscountIntent,
  kind: PayrollDiscountIntentSubmissionKind,
): Promise<void> {
  busyId.value = item.id
  error.value = ''
  errorRemediation.value = null
  try {
    const response = await payrollDiscountIntentsApi.preview(
      item.id,
      environment.value,
      kind,
    )
    previewXml.value = { id: item.id, xml: response.xml }
  } catch (cause) {
    error.value = message(cause, t('payroll.discountIntents.errors.actionFailed'))
    errorRemediation.value = remediationOf(cause, item.employment_id)
  } finally {
    busyId.value = null
  }
}

async function accept(item: PayrollDiscountIntent): Promise<void> {
  busyId.value = item.id
  await run(
    () => payrollDiscountIntentsApi.recordReceipt(item.id, environment.value, {
      outcome: 'accepted',
      accepted_on: acceptedOn.value[item.id] ?? '',
    }),
    t('payroll.discountIntents.accepted'),
  )
  busyId.value = null
}

async function reject(item: PayrollDiscountIntent): Promise<void> {
  busyId.value = item.id
  await run(
    () => payrollDiscountIntentsApi.recordReceipt(item.id, environment.value, {
      outcome: 'rejected',
      reason: rejectionReason.value[item.id] ?? '',
    }),
    t('payroll.discountIntents.rejected'),
  )
  busyId.value = null
}

async function requestEnd(item: PayrollDiscountIntent): Promise<void> {
  busyId.value = item.id
  await run(
    () => payrollDiscountIntentsApi.requestEnd(
      item.id,
      environment.value,
      endOn.value[item.id] ?? '',
    ),
    t('payroll.discountIntents.endRequested'),
  )
  busyId.value = null
}

async function recordInformed(item: PayrollDiscountIntent): Promise<void> {
  busyId.value = item.id
  await run(
    () => payrollDiscountIntentsApi.recordEmployeeInformed(
      item.id,
      environment.value,
      informedOn.value[item.id] ?? '',
    ),
    t('payroll.discountIntents.informedRecorded'),
  )
  busyId.value = null
}

async function confirmEnd(item: PayrollDiscountIntent): Promise<void> {
  busyId.value = item.id
  await run(
    () => payrollDiscountIntentsApi.recordReceipt(item.id, environment.value, {
      outcome: 'ended',
      accepted_on: acceptedOn.value[item.id] ?? '',
    }),
    t('payroll.discountIntents.ended'),
  )
  busyId.value = null
}

/**
 * Proč je akce zhasnutá — podle SKUTEČNÉ příčiny.
 *
 * Dřív měla každá akce jedinou pevnou větu („vyplňte datum přijetí"), a tu
 * ukazovala i čtenáři bez práva zápisu. Ten pak datum vyplnil, tlačítko
 * zůstalo zhasnuté a hláška pod ním dál tvrdila totéž — obrazovka lhala
 * o tom, co se po uživateli chce.
 */
function blockedReason(missingFieldKey: string, missing: boolean): string | undefined {
  if (!canWrite.value) return t('payroll.discountIntents.hints.readOnly')
  return missing && missingFieldKey !== '' ? t(missingFieldKey) : undefined
}

/*
 * Poučení zaměstnance (§ 23d odst. 2) lze doplnit i dodatečně, jinak by
 * upozornění v mzdovém běhu nešlo odstranit. U záměru převzatého z předchozího
 * programu se nevede (poučení evidoval ten program), u zrušeného a odmítnutého
 * nemá smysl.
 */
function canRecordInformed(item: PayrollDiscountIntent): boolean {
  return !item.predecessor_source
    && !item.employee_informed_on
    && item.status !== 'cancelled'
    && item.status !== 'rejected'
}

function actionsFor(item: PayrollDiscountIntent): ActionItem[] {
  const busy = busyId.value === item.id
  return [
    {
      key: 'preview',
      label: t('payroll.discountIntents.actions.preview'),
      icon: 'eye',
      tier: 'secondary',
      variant: 'neutral',
      loading: busy,
      show: item.status === 'draft' || item.status === 'submitted',
      run: () => void preview(item, 'start'),
    },
    {
      key: 'prepare',
      label: t('payroll.discountIntents.actions.prepare'),
      icon: 'check',
      tier: 'primary',
      variant: 'primary',
      loading: busy,
      disabled: !canWrite,
      disabledReason: blockedReason('', false),
      show: item.status === 'draft',
      run: () => void prepare(item, 'start'),
    },
    {
      key: 'accept',
      label: t('payroll.discountIntents.actions.accept'),
      icon: 'check',
      tier: 'primary',
      variant: 'success',
      loading: busy,
      disabled: !canWrite || !(acceptedOn.value[item.id] ?? ''),
      disabledReason: blockedReason(
        'payroll.discountIntents.hints.acceptedOnRequired',
        !(acceptedOn.value[item.id] ?? ''),
      ),
      show: item.status === 'submitted',
      run: () => void accept(item),
    },
    {
      key: 'reject',
      label: t('payroll.discountIntents.actions.reject'),
      icon: 'x',
      tier: 'secondary',
      variant: 'danger',
      loading: busy,
      disabled: !canWrite || !(rejectionReason.value[item.id] ?? ''),
      disabledReason: blockedReason(
        'payroll.discountIntents.hints.rejectionReasonRequired',
        !(rejectionReason.value[item.id] ?? ''),
      ),
      show: item.status === 'submitted',
      run: () => void reject(item),
    },
    {
      key: 'end',
      label: t('payroll.discountIntents.actions.end'),
      icon: 'calendar',
      tier: 'secondary',
      variant: 'neutral',
      loading: busy,
      disabled: !canWrite || !(endOn.value[item.id] ?? ''),
      disabledReason: blockedReason(
        'payroll.discountIntents.hints.endOnRequired',
        !(endOn.value[item.id] ?? ''),
      ),
      show: item.status === 'accepted' && item.intent_to === null,
      run: () => void requestEnd(item),
    },
    {
      key: 'prepare-end',
      label: t('payroll.discountIntents.actions.prepareEnd'),
      icon: 'check',
      tier: 'primary',
      variant: 'primary',
      loading: busy,
      disabled: !canWrite,
      disabledReason: blockedReason('', false),
      show: item.status === 'accepted' && item.intent_to !== null,
      run: () => void prepare(item, 'end'),
    },
    {
      key: 'confirm-end',
      label: t('payroll.discountIntents.actions.confirmEnd'),
      icon: 'check',
      tier: 'secondary',
      variant: 'success',
      loading: busy,
      disabled: !canWrite || !(acceptedOn.value[item.id] ?? ''),
      disabledReason: blockedReason(
        'payroll.discountIntents.hints.acceptedOnRequired',
        !(acceptedOn.value[item.id] ?? ''),
      ),
      show: item.status === 'accepted' && item.intent_to !== null,
      run: () => void confirmEnd(item),
    },
    {
      key: 'inform',
      label: t('payroll.discountIntents.actions.recordInformed'),
      icon: 'calendar',
      tier: 'secondary',
      variant: 'neutral',
      loading: busy,
      disabled: !canWrite || !(informedOn.value[item.id] ?? ''),
      disabledReason: blockedReason(
        'payroll.discountIntents.hints.informedOnRequired',
        !(informedOn.value[item.id] ?? ''),
      ),
      show: canRecordInformed(item),
      run: () => void recordInformed(item),
    },
    {
      key: 'cancel',
      label: t('payroll.discountIntents.actions.cancel'),
      icon: 'trash',
      tier: 'overflow',
      variant: 'danger',
      loading: busy,
      disabled: !canWrite,
      disabledReason: blockedReason('', false),
      show: item.status === 'submitted' || item.status === 'accepted',
      run: () => void prepare(item, 'cancellation'),
    },
  ]
}

watch(personId, value => {
  if (value !== null) {
    void loadEmployments(value)
  } else {
    employments.value = []
    employmentId.value = null
  }
})
watch(environment, () => void load())
onMounted(async () => {
  await load()
})
</script>

<template>
  <div class="space-y-4" data-test="discount-intents-panel">
    <div class="rounded-xl border border-neutral-200 bg-surface p-4 text-sm text-neutral-700">
      <h3 class="text-base font-semibold text-neutral-900">
        {{ t('payroll.discountIntents.title') }}
      </h3>
      <p class="mt-1 max-w-prose">
        {{ t('payroll.discountIntents.intro') }}
      </p>
      <p class="mt-2 max-w-prose">
        {{ t('payroll.discountIntents.importHint') }}
        <RouterLink
          v-if="canWrite && auth.canWrite('payroll.person.write')"
          :to="{ name: 'payroll-imports', query: { tab: 'registration' } }"
          data-test="discount-intents-import"
          class="font-medium underline"
        >
          {{ t('payroll.discountIntents.importAccepted') }}
        </RouterLink>
      </p>
      <p class="mt-2 max-w-prose text-xs text-neutral-500">
        {{ t('payroll.discountIntents.legalBasis') }}
      </p>
    </div>

    <div
      v-if="error"
      data-test="discount-intents-error"
      class="rounded-xl border border-danger-500/30 bg-danger-50 p-4 text-sm text-danger-700"
      role="alert"
    >
      <p>{{ error }}</p>
      <RouterLink
        v-if="errorRemediation"
        :to="errorRemediation.path"
        data-test="discount-intents-error-remediation"
        class="mt-2 whitespace-nowrap"
        :class="btnOutlineSm('warning')"
      >
        <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <path :d="ICONS.edit" />
        </svg>
        {{ t(errorRemediation.actionKey) }}
      </RouterLink>
    </div>

    <div
      v-if="success"
      data-test="discount-intents-success"
      class="rounded-xl border border-success-500/30 bg-success-50 p-4 text-sm text-success-700"
      role="status"
    >
      {{ success }}
    </div>

    <div
      v-if="transitionalItems.length"
      data-test="discount-intents-transitional"
      class="rounded-xl border border-warning-500/30 bg-warning-50 p-4 text-sm text-warning-800"
      role="alert"
    >
      {{ t('payroll.discountIntents.transitionalWarning') }}
      <ul class="mt-2 list-disc space-y-1 pl-5">
        <li v-for="item in transitionalItems" :key="item.id">
          {{ item.employee_name }} - {{ formatDate(item.intent_from) }}
        </li>
      </ul>
    </div>

    <div class="space-y-4 rounded-xl border border-neutral-200 bg-surface p-4">
      <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
        <div class="block text-sm">
          <span class="mb-1 block font-medium text-neutral-700">
            {{ t('payroll.discountIntents.person') }}
          </span>
          <PayrollPersonSearchSelect
            v-model="personId"
            data-test="discount-intent-person"
            :label="t('payroll.discountIntents.person')"
            :clearable="false"
          />
        </div>
        <label class="block text-sm">
          <span class="mb-1 block font-medium text-neutral-700">
            {{ t('payroll.discountIntents.employment') }}
          </span>
          <SearchableSelect v-model="employmentId" :options="employmentOptions" />
        </label>
        <label class="block text-sm">
          <span class="mb-1 block font-medium text-neutral-700">
            {{ t('payroll.discountIntents.intentFrom') }}
          </span>
          <DateInput
            v-model="intentFrom"
            class="w-full rounded-lg border border-neutral-300 bg-surface p-2 text-sm text-neutral-900"
            data-test="discount-intent-from" />
        </label>
        <label class="block text-sm">
          <span class="mb-1 block font-medium text-neutral-700">
            {{ t('payroll.discountIntents.employeeInformedOn') }}
          </span>
          <DateInput
            v-model="employeeInformedOn"
            class="w-full rounded-lg border border-neutral-300 bg-surface p-2 text-sm text-neutral-900"
            data-test="discount-intent-informed-on" />
          <span class="mt-1 block text-xs text-neutral-500">
            {{ t('payroll.discountIntents.employeeInformedHint') }}
          </span>
        </label>
        <div v-if="submissionTestAllowed" class="block text-sm">
          <span class="mb-1 block font-medium text-neutral-700">
            {{ t('payroll.regzel.environment.label') }}
          </span>
          <EnvironmentSwitch
            v-model="environment"
            :aria-label="t('payroll.regzel.environment.label')"
            data-test="discount-intent-environment"
          />
        </div>
      </div>

      <ActionBar
        :actions="[{
          key: 'create',
          label: t('payroll.discountIntents.actions.create'),
          icon: 'plus',
          tier: 'primary',
          variant: 'primary',
          loading: creating,
          disabled: !canCreate,
          disabledReason: canWrite
            ? t('payroll.discountIntents.hints.createRequirements')
            : t('payroll.discountIntents.hints.readOnly'),
          run: () => void create(),
        }]"
      />
    </div>

    <div v-if="loading" class="h-48 animate-pulse rounded-xl bg-neutral-100" />

    <div v-else-if="!items.length" class="rounded-xl border border-neutral-200 bg-surface p-4 text-sm text-neutral-600">
      {{ t('payroll.discountIntents.empty') }}
    </div>

    <ul v-else class="space-y-3" data-test="discount-intents-list">
      <li
        v-for="item in items"
        :key="item.id"
        class="rounded-xl border border-neutral-200 bg-surface p-4 text-sm"
        :data-test="`discount-intent-${item.id}`"
      >
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div>
            <p class="font-medium text-neutral-900">{{ item.employee_name }}</p>
            <p class="text-xs text-neutral-500">
              {{ t('payroll.discountIntents.reasons.' + item.discount_reason) }}
            </p>
          </div>
          <span
            class="rounded-full px-2 py-0.5 text-xs font-medium"
            :class="item.evidences_discount
              ? 'bg-success-50 text-success-700'
              : 'bg-neutral-100 text-neutral-600'"
            :data-test="`discount-intent-status-${item.id}`"
          >
            {{ t('payroll.discountIntents.statuses.' + item.status) }}
          </span>
        </div>

        <dl class="mt-3 grid gap-2 sm:grid-cols-5">
          <div>
            <dt class="text-xs text-neutral-500">{{ t('payroll.discountIntents.intentFrom') }}</dt>
            <dd class="font-medium">{{ formatDate(item.intent_from) }}</dd>
          </div>
          <div>
            <dt class="text-xs text-neutral-500">{{ t('payroll.discountIntents.intentTo') }}</dt>
            <dd class="font-medium">{{ formatDate(item.intent_to) }}</dd>
          </div>
          <div>
            <dt class="text-xs text-neutral-500">{{ t('payroll.discountIntents.acceptedOn') }}</dt>
            <dd class="font-medium">{{ formatDate(item.accepted_on) }}</dd>
          </div>
          <div>
            <dt class="text-xs text-neutral-500">{{ t('payroll.discountIntents.dueOn') }}</dt>
            <dd class="font-medium">{{ formatDate(item.notification_due_on) }}</dd>
          </div>
          <div v-if="!item.predecessor_source">
            <dt class="text-xs text-neutral-500">{{ t('payroll.discountIntents.employeeInformedOn') }}</dt>
            <dd class="font-medium" :data-test="`discount-intent-informed-${item.id}`">
              {{ item.employee_informed_on ? formatDate(item.employee_informed_on) : '—' }}
            </dd>
          </div>
        </dl>

        <p
          v-if="!item.evidences_discount"
          class="mt-3 rounded-lg bg-warning-50 p-2 text-xs text-warning-800"
          :data-test="`discount-intent-not-evidenced-${item.id}`"
        >
          {{ t('payroll.discountIntents.notEvidenced') }}
        </p>
        <p
          v-if="item.predecessor_source"
          class="mt-2 rounded-lg bg-neutral-50 p-2 text-xs text-neutral-700"
          :data-test="`discount-intent-predecessor-${item.id}`"
        >
          {{ t('payroll.discountIntents.predecessor') }}
        </p>
        <p
          v-else-if="item.registration_after_notification_due"
          class="mt-2 rounded-lg bg-danger-50 p-2 text-xs text-danger-700"
          :data-test="`discount-intent-registration-late-${item.id}`"
        >
          {{ t('payroll.discountIntents.registrationLate', { date: formatDate(item.registration_submitted_on) }) }}
        </p>
        <p
          v-else-if="item.registration_submitted_on === null && (item.status === 'draft' || item.status === 'submitted')"
          class="mt-2 rounded-lg bg-warning-50 p-2 text-xs text-warning-800"
          :data-test="`discount-intent-registration-missing-${item.id}`"
        >
          {{ t('payroll.discountIntents.registrationMissing') }}
        </p>
        <p
          v-if="item.rejection_reason"
          class="mt-2 rounded-lg bg-danger-50 p-2 text-xs text-danger-700"
        >
          {{ item.rejection_reason }}
        </p>

        <div class="mt-3 grid gap-3 sm:grid-cols-3">
          <label v-if="item.status === 'submitted' || item.status === 'accepted'" class="block text-xs">
            <span class="mb-1 block font-medium text-neutral-700">
              {{ t('payroll.discountIntents.acceptedOnInput') }}
            </span>
            <DateInput
              v-model="acceptedOn[item.id]"
              class="w-full rounded-lg border border-neutral-300 bg-surface p-2 text-sm text-neutral-900"
              :data-test="`discount-intent-accepted-on-${item.id}`" />
          </label>
          <label v-if="item.status === 'submitted'" class="block text-xs">
            <span class="mb-1 block font-medium text-neutral-700">
              {{ t('payroll.discountIntents.rejectionReason') }}
            </span>
            <input
              v-model="rejectionReason[item.id]"
              type="text"
              maxlength="190"
              class="w-full rounded-lg border border-neutral-300 bg-surface p-2 text-sm text-neutral-900"
              :data-test="`discount-intent-reason-${item.id}`"
            >
          </label>
          <label v-if="canRecordInformed(item)" class="block text-xs">
            <span class="mb-1 block font-medium text-neutral-700">
              {{ t('payroll.discountIntents.informedOnInput') }}
            </span>
            <DateInput
              v-model="informedOn[item.id]"
              class="w-full rounded-lg border border-neutral-300 bg-surface p-2 text-sm text-neutral-900"
              :data-test="`discount-intent-informed-on-${item.id}`" />
          </label>
          <label v-if="item.status === 'accepted' && item.intent_to === null" class="block text-xs">
            <span class="mb-1 block font-medium text-neutral-700">
              {{ t('payroll.discountIntents.endOnInput') }}
            </span>
            <DateInput
              v-model="endOn[item.id]"
              class="w-full rounded-lg border border-neutral-300 p-2 text-sm"
              :data-test="`discount-intent-end-on-${item.id}`" />
          </label>
        </div>

        <ActionBar class="mt-3" :actions="actionsFor(item)" />

        <!--
          Náhled musí jít zavřít. Dokud tu zavírací tlačítko nebylo, zůstalo
          rozbalené XML na obrazovce až do přenačtení seznamu a překrývalo
          zbytek karty — přitom je to jen kontrolní pohled, ne pracovní krok.
        -->
        <div v-if="previewXml && previewXml.id === item.id" class="mt-3">
          <div class="flex justify-end">
            <button
              type="button"
              :class="btnOutlineSm('neutral')"
              :data-test="`discount-intent-preview-close-${item.id}`"
              @click="previewXml = null"
            >
              <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path :d="ICONS.x" />
              </svg>
              {{ t('common.close') }}
            </button>
          </div>
          <pre
            class="mt-2 max-h-72 overflow-auto rounded-lg bg-neutral-900 p-3 text-xs text-neutral-100"
            :data-test="`discount-intent-preview-${item.id}`"
          >{{ previewXml.xml }}</pre>
        </div>
      </li>
    </ul>
  </div>
</template>
