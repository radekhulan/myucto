<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import {
  payrollAgreementTemplatesApi,
  type PayrollAgreementTemplate,
  type PayrollAgreementTemplateInput,
} from '@/api/payrollAgreementTemplates'
import FieldNote from '@/components/ui/FieldNote.vue'
import { btnFilledSm, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { formatMoneyMinor } from '@/composables/useFormat'
import { parsePayrollAmountToMinor } from './payrollComponentsUi'
import { apiErrorField } from './payrollFieldFeedback'

const props = defineProps<{ canWrite: boolean }>()
const { t } = useI18n()
const templates = ref<PayrollAgreementTemplate[]>([])
const editing = ref<PayrollAgreementTemplate | null>(null)
const draft = ref<{
  name: string
  active: boolean
  relation_type: 'dpp' | 'dpc'
  remuneration_type: 'hourly' | 'monthly'
  amount: string
  weekly_hours: string
  work_place: string
  regular_workplace: string
} | null>(null)
const loading = ref(true)
const saving = ref(false)
const loadError = ref('')
const error = ref('')
const errorField = ref<string | null>(null)
const status = ref('')
const INPUT = 'mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm text-neutral-900'

async function load() {
  loading.value = true
  loadError.value = ''
  try {
    templates.value = await payrollAgreementTemplatesApi.list()
  } catch (exception) {
    loadError.value = apiErrorMessage(exception, t('payroll.agreement_templates.load_failed'))
  } finally {
    loading.value = false
  }
}

function open(template: PayrollAgreementTemplate | null = null) {
  if (!props.canWrite) return
  editing.value = template
  const amount = template?.remuneration_type === 'hourly' ? template.hourly_rate_minor : template?.monthly_gross_minor
  draft.value = {
    name: template?.name ?? '',
    active: template?.active ?? true,
    relation_type: template?.relation_type ?? 'dpp',
    remuneration_type: template?.remuneration_type ?? 'hourly',
    amount: amount == null ? '' : (amount / 100).toFixed(2),
    weekly_hours: template?.weekly_hours ?? '',
    work_place: template?.work_place ?? '',
    regular_workplace: template?.regular_workplace ?? '',
  }
  error.value = ''
  errorField.value = null
  status.value = ''
}

function fieldError(field: string): string | null {
  return errorField.value === field ? error.value : null
}

async function save() {
  if (!props.canWrite || !draft.value || saving.value) return
  error.value = ''
  errorField.value = null
  const { amount, name, active, relation_type, remuneration_type, weekly_hours, work_place, regular_workplace } = draft.value
  const rateMinor = parsePayrollAmountToMinor(amount)
  if (!name.trim()) {
    errorField.value = 'name'
    error.value = t('payroll.agreement_templates.name_required')
    return
  }
  if (rateMinor === null || rateMinor <= 0) {
    errorField.value = 'amount'
    error.value = t('payroll.agreement_templates.amount_invalid')
    return
  }
  const hours = weekly_hours.trim().replace(',', '.')
  if (hours !== '' && (!/^\d{1,3}(?:\.\d{1,2})?$/.test(hours) || Number(hours) > 168 || Number(hours) <= 0)) {
    errorField.value = 'weekly_hours'
    error.value = t('payroll.agreement_templates.hours_invalid')
    return
  }
  const input: PayrollAgreementTemplateInput = {
    name: name.trim(), active, relation_type, remuneration_type,
    hourly_rate_minor: remuneration_type === 'hourly' ? rateMinor : null,
    monthly_gross_minor: remuneration_type === 'monthly' ? rateMinor : null,
    weekly_hours: hours || null,
    work_place: work_place.trim() || null,
    regular_workplace: regular_workplace.trim() || null,
  }
  saving.value = true
  try {
    const updated = editing.value
      ? await payrollAgreementTemplatesApi.update(editing.value.id, { ...input, row_version: editing.value.row_version })
      : await payrollAgreementTemplatesApi.create(input)
    if (editing.value) {
      templates.value = templates.value.map(template => template.id === updated.id ? updated : template)
    } else {
      templates.value = [...templates.value, updated]
    }
    draft.value = null
    status.value = t('payroll.agreement_templates.saved')
  } catch (exception) {
    const field = apiErrorField(exception)
    errorField.value = field === 'hourly_rate_minor' || field === 'monthly_gross_minor'
      ? 'amount'
      : field !== null && ['name', 'relation_type', 'remuneration_type', 'weekly_hours', 'work_place', 'regular_workplace'].includes(field)
        ? field
        : null
    error.value = apiErrorMessage(exception, t('payroll.agreement_templates.save_failed'))
  } finally {
    saving.value = false
  }
}

onMounted(load)
</script>

<template>
  <section class="space-y-4 rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-5" data-test="agreement-template-settings">
    <header class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 class="text-base font-semibold text-neutral-900">{{ t('payroll.agreement_templates.title') }}</h2>
        <p class="mt-1 max-w-prose text-sm text-neutral-600">{{ t('payroll.agreement_templates.description') }}</p>
      </div>
      <button v-if="canWrite && !draft && !loading && !loadError" type="button" :class="btnFilledSm('primary')" data-test="agreement-template-create" @click="open()">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
        {{ t('payroll.agreement_templates.new') }}
      </button>
    </header>

    <p v-if="loading" class="text-sm text-neutral-500" role="status">{{ t('common.loading') }}</p>
    <div v-else-if="loadError" class="flex flex-wrap items-center gap-2 text-sm text-danger-700" role="alert">
      <span>{{ loadError }}</span>
      <button type="button" :class="btnOutlineSm('neutral')" @click="load">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
        {{ t('payroll.agreement_templates.reload') }}
      </button>
    </div>
    <p v-else-if="templates.length === 0 && !draft" class="text-sm text-neutral-600">{{ t('payroll.agreement_templates.empty') }}</p>
    <p v-if="status" class="text-sm text-success-700" role="status">{{ status }}</p>

    <form v-if="draft" class="rounded-lg border border-payroll-500/30 p-3" data-test="agreement-template-editor" novalidate @submit.prevent="save">
      <fieldset :disabled="saving" class="grid min-w-0 grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <label class="text-xs font-medium text-neutral-700">
          {{ t('payroll.agreement_templates.name') }}
          <input v-model="draft.name" :class="INPUT" maxlength="120" required :aria-invalid="!!fieldError('name')" data-test="agreement-template-name">
          <FieldNote :error="fieldError('name')" />
        </label>
        <label class="text-xs font-medium text-neutral-700">
          {{ t('payroll.people.relation_type') }}
          <select v-model="draft.relation_type" :class="INPUT" data-test="agreement-template-relation">
            <option value="dpp">{{ t('payroll.people.relations.dpp') }}</option>
            <option value="dpc">{{ t('payroll.people.relations.dpc') }}</option>
          </select>
          <FieldNote :error="fieldError('relation_type')" />
        </label>
        <label class="text-xs font-medium text-neutral-700">
          {{ t('payroll.people.remuneration.type') }}
          <select v-model="draft.remuneration_type" :class="INPUT" data-test="agreement-template-remuneration">
            <option value="hourly">{{ t('payroll.people.remuneration.hourly_reward') }}</option>
            <option value="monthly">{{ t('payroll.people.remuneration.monthly_reward') }}</option>
          </select>
          <FieldNote :error="fieldError('remuneration_type')" />
        </label>
        <label class="text-xs font-medium text-neutral-700">
          {{ t(draft.remuneration_type === 'hourly' ? 'payroll.people.remuneration.hourly_rate' : 'payroll.people.remuneration.monthly_reward') }}
          <input v-model="draft.amount" :class="INPUT" inputmode="decimal" required :aria-invalid="!!fieldError('amount')" data-test="agreement-template-amount">
          <FieldNote :error="fieldError('amount')" />
        </label>
        <label class="text-xs font-medium text-neutral-700">
          {{ t('payroll.people.weekly_hours') }}
          <input v-model="draft.weekly_hours" :class="INPUT" inputmode="decimal" :aria-invalid="!!fieldError('weekly_hours')" data-test="agreement-template-hours">
          <FieldNote :error="fieldError('weekly_hours')" />
        </label>
        <label class="text-xs font-medium text-neutral-700">
          {{ t('payroll.agreement_templates.work_place') }}
          <input v-model="draft.work_place" :class="INPUT" maxlength="255" :aria-invalid="!!fieldError('work_place')" data-test="agreement-template-work-place">
          <FieldNote :error="fieldError('work_place')" />
        </label>
        <label class="text-xs font-medium text-neutral-700">
          {{ t('payroll.people.regular_workplace') }}
          <input v-model="draft.regular_workplace" :class="INPUT" maxlength="255" :aria-invalid="!!fieldError('regular_workplace')" data-test="agreement-template-regular-workplace">
          <FieldNote :error="fieldError('regular_workplace')" />
        </label>
        <label class="inline-flex items-center gap-2 self-end pb-2 text-sm text-neutral-700">
          <input v-model="draft.active" type="checkbox" class="rounded border-neutral-300 text-payroll-600" data-test="agreement-template-active">
          {{ t('payroll.employer.active') }}
        </label>
      </fieldset>
      <p v-if="error && !errorField" class="mt-2 text-sm text-danger-700" role="alert">{{ error }}</p>
      <div class="mt-3 flex flex-wrap justify-end gap-2">
        <button type="button" :class="btnOutlineSm('neutral')" :disabled="saving" @click="draft = null">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
        <button type="submit" :class="btnFilledSm('primary')" :disabled="saving" data-test="agreement-template-save">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ t(saving ? 'common.saving' : 'common.save') }}
        </button>
      </div>
    </form>

    <ul v-if="templates.length" class="divide-y divide-neutral-200 rounded-lg border border-neutral-200">
      <li v-for="template in templates" :key="template.id" class="flex flex-wrap items-center justify-between gap-2 p-3" :data-test="`agreement-template-${template.id}`">
        <div class="min-w-0">
          <p class="break-words text-sm font-medium text-neutral-900">{{ template.name }}</p>
          <p class="text-xs text-neutral-600">
            {{ t(`payroll.people.relations.${template.relation_type}`) }} ·
            {{ template.remuneration_type === 'hourly'
              ? t('payroll.agreement_templates.hourly_preview', { amount: formatMoneyMinor(template.hourly_rate_minor) })
              : t('payroll.agreement_templates.monthly_preview', { amount: formatMoneyMinor(template.monthly_gross_minor) }) }}
            <template v-if="!template.active"> · {{ t('payroll.employer.inactive') }}</template>
          </p>
        </div>
        <button v-if="canWrite" type="button" :class="btnOutlineSm('neutral')" :disabled="saving" :data-test="`agreement-template-edit-${template.id}`" @click="open(template)">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
          {{ t('common.edit') }}
        </button>
      </li>
    </ul>
  </section>
</template>
