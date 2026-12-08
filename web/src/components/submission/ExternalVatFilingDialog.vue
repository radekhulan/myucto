<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Modal from '@/components/ui/Modal.vue'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import VatClearingPeriodsTable from '@/components/accounting/VatClearingPeriodsTable.vue'
import { epoSubmissionsApi, type ExternalVatFilingResult } from '@/api/epoSubmissions'
import type { VatClearingPreview } from '@/api/vatClearing'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { formatDate, formatMoney } from '@/composables/useFormat'

/**
 * Zápis přiznání k DPH, kontrolních a souhrnných hlášení podaných mimo MyÚčto
 * (předchozí program, portál EPO) za rozsah období. Období se pak počítá jako
 * podané: kontrola přiznání k dani z příjmů, ochrana podaných období a zámek účtování.
 *
 * U přiznání k DPH ukáže náhled vyrovnání po obdobích (VatClearingPeriodsTable): co by se
 * zaúčtovalo, co už je vyrovnané a kde se našlo cizí vyrovnání z převzatého deníku.
 * Předvybraná jsou jen období, která server doporučuje zaúčtovat; změněný náhled server
 * odmítne a dialog si načte nový.
 */
const props = defineProps<{ periodicity?: 'monthly' | 'quarterly'; from?: string; to?: string }>()
const emit = defineEmits<{ close: []; recorded: [result: ExternalVatFilingResult] }>()
const { t } = useI18n()

const FORMS = ['dphdp3', 'dphkh1', 'dphshv'] as const
const forms = ref<string[]>(['dphdp3', 'dphkh1'])
const periodicity = ref<'monthly' | 'quarterly'>(props.periodicity ?? 'monthly')
const from = ref(props.from ?? '')
const to = ref(props.to ?? props.from ?? '')
const filedOn = ref('')
const note = ref('')
const busy = ref(false)
const error = ref('')
const result = ref<ExternalVatFilingResult | null>(null)

const preview = ref<VatClearingPreview | null>(null)
const previewLoading = ref(false)
const previewError = ref('')
const clearing = ref<Record<string, boolean>>({})
const declared = ref<Record<string, string>>({})

const rangeValid = computed(() => /^\d{4}-\d{2}$/.test(from.value) && /^\d{4}-\d{2}$/.test(to.value) && from.value <= to.value)
const valid = computed(() => forms.value.length > 0 && rangeValid.value && note.value.trim().length >= 3)
const withReturns = computed(() => forms.value.includes('dphdp3'))

function periodLabel(row: { period_year: number; period_month: number | null; period_quarter: number | null }) {
  return row.period_month !== null ? `${row.period_month}/${row.period_year}` : `Q${row.period_quarter} ${row.period_year}`
}

let previewSeq = 0
async function loadPreview() {
  const seq = ++previewSeq
  previewError.value = ''
  if (!withReturns.value || !rangeValid.value) {
    preview.value = null
    return
  }
  previewLoading.value = true
  try {
    const data = await epoSubmissionsApi.previewExternal({ forms: forms.value, periodicity: periodicity.value, from: from.value, to: to.value })
    if (seq !== previewSeq) return
    preview.value = data
    clearing.value = Object.fromEntries(data.periods.map(p => [p.period_key, p.preselected && data.can_post]))
  } catch (e) {
    if (seq !== previewSeq) return
    preview.value = null
    previewError.value = apiErrorMessage(e, t('common.error'))
  } finally {
    if (seq === previewSeq) previewLoading.value = false
  }
}
watch([periodicity, from, to, withReturns], () => { void loadPreview() }, { immediate: true })

function declaredPayload(): Record<string, number> {
  const out: Record<string, number> = {}
  for (const [key, raw] of Object.entries(declared.value)) {
    const value = Number(raw.replace(/\s/g, '').replace(',', '.'))
    if (raw.trim() !== '' && Number.isFinite(value)) out[key] = value
  }
  return out
}

async function submit() {
  if (!valid.value || busy.value) return
  busy.value = true
  error.value = ''
  try {
    const clearingPayload = withReturns.value && preview.value
      ? Object.fromEntries(Object.entries(clearing.value).filter(([, v]) => v))
      : {}
    result.value = await epoSubmissionsApi.recordExternal({
      forms: forms.value, periodicity: periodicity.value, from: from.value, to: to.value,
      ...(filedOn.value ? { filed_on: filedOn.value } : {}), note: note.value.trim(),
      ...(withReturns.value && preview.value ? {
        clearing: clearingPayload,
        declared: declaredPayload(),
        preview_hash: preview.value.preview_hash,
      } : {}),
    })
    emit('recorded', result.value)
  } catch (e) {
    if (apiErrorCode(e) === 'preview_changed') {
      error.value = t('accounting.vat_clearing_review.preview_changed')
      await loadPreview()
    } else {
      error.value = apiErrorMessage(e, t('common.error'))
    }
  } finally {
    busy.value = false
  }
}

function clearingResultLabel(status: string): string {
  const key = `accounting.vat_clearing_review.result.${status}`
  const label = t(key)
  return label === key ? status : label
}

const actions = computed<DialogAction[]>(() => result.value
  ? [{ key: 'close', label: t('common.close'), icon: 'check', tier: 'primary', variant: 'primary', run: () => emit('close') }]
  : [
      { key: 'cancel', label: t('common.cancel'), icon: 'x', run: () => emit('close') },
      { key: 'record', label: t('reports.submissions.external.submit'), icon: 'check', tier: 'primary', variant: 'success',
        disabled: !valid.value || busy.value || previewLoading.value, loading: busy.value, run: submit },
    ])
</script>

<template>
  <Modal :title="t('reports.submissions.external.title')" :width-class="withReturns && preview?.periods.length ? 'max-w-5xl' : 'max-w-xl'" @close="emit('close')">
    <div class="space-y-4 text-sm" data-testid="external-vat-filing">
      <p class="text-neutral-600">{{ t('reports.submissions.external.intro') }}</p>
      <template v-if="!result">
        <fieldset class="space-y-1">
          <legend class="font-medium text-neutral-700">{{ t('reports.submissions.external.forms') }}</legend>
          <label v-for="form in FORMS" :key="form" class="flex items-center gap-2">
            <input v-model="forms" type="checkbox" :value="form" />
            {{ t(`reports.submissions.external.form.${form}`) }}
          </label>
        </fieldset>
        <div class="flex flex-wrap gap-3">
          <label class="block">{{ t('reports.submissions.external.periodicity') }}
            <select v-model="periodicity" class="mt-1 block h-9 rounded border border-neutral-300 px-2">
              <option value="monthly">{{ t('reports.submissions.external.monthly') }}</option>
              <option value="quarterly">{{ t('reports.submissions.external.quarterly') }}</option>
            </select>
          </label>
          <label class="block">{{ t('reports.submissions.external.from') }}
            <input v-model="from" type="month" required class="mt-1 block h-9 rounded border border-neutral-300 px-2" />
          </label>
          <label class="block">{{ t('reports.submissions.external.to') }}
            <input v-model="to" type="month" required class="mt-1 block h-9 rounded border border-neutral-300 px-2" />
          </label>
        </div>
        <label class="block">{{ t('reports.submissions.external.filed_on') }}
          <input v-model="filedOn" type="date" class="mt-1 block h-9 rounded border border-neutral-300 px-2" />
          <span class="mt-1 block text-xs text-neutral-500">{{ t('reports.submissions.external.filed_on_hint') }}</span>
        </label>
        <label class="block">{{ t('reports.submissions.external.note') }}
          <textarea v-model="note" rows="2" maxlength="500" class="mt-1 block w-full rounded border border-neutral-300 px-2 py-1"
            :placeholder="t('reports.submissions.external.note_placeholder')" />
        </label>
        <section v-if="withReturns" class="space-y-2" data-testid="external-clearing">
          <h3 class="font-medium text-neutral-700">{{ t('reports.submissions.external.clearing_title') }}</h3>
          <p class="text-xs text-neutral-500">{{ t('reports.submissions.external.clearing_hint') }}</p>
          <p v-if="previewLoading" class="text-neutral-500">{{ t('checks.loading') }}</p>
          <p v-else-if="previewError" role="alert" class="text-danger-600">{{ previewError }}</p>
          <VatClearingPeriodsTable v-else-if="preview && preview.periods.length" v-model:selected="clearing" v-model:declared="declared"
            :periods="preview.periods" :can-post="preview.can_post" show-declared @navigate="emit('close')" />
          <p v-else-if="rangeValid" class="text-neutral-500">{{ t('reports.submissions.external.clearing_empty') }}</p>
        </section>
        <p class="rounded-md border border-warning-300 bg-warning-50 p-2 text-xs text-warning-800">{{ t('reports.submissions.external.lock_hint') }}</p>
      </template>
      <div v-else class="space-y-2" role="status">
        <p class="font-medium text-success-700">{{ t('reports.submissions.external.created', { n: result.created.length }) }}</p>
        <ul v-if="result.skipped.length" class="list-disc pl-5 text-neutral-600">
          <li v-for="row in result.skipped" :key="`${row.form_code}-${periodLabel(row)}`">
            {{ t(`reports.submissions.external.form.${row.form_code}`) }} {{ periodLabel(row) }}: {{ t(`reports.submissions.external.skipped.${row.reason}`) }}
          </li>
        </ul>
        <ul v-if="result.clearing?.length" class="list-disc pl-5 text-neutral-600" data-testid="external-clearing-result">
          <li v-for="row in result.clearing" :key="row.period_key">
            {{ t('reports.submissions.external.clearing_result', { period: row.period_key, status: clearingResultLabel(row.status) }) }}
            <RouterLink v-if="row.entry_id && row.status === 'posted'" :to="{ name: 'accounting-journal', query: { entry_id: row.entry_id } }"
              class="text-primary-600 hover:underline" @click="emit('close')">#{{ row.entry_id }}</RouterLink>
          </li>
        </ul>
        <ul v-if="result.declared?.some(d => d.warning)" class="list-disc pl-5 text-warning-700" data-testid="external-declared-result">
          <li v-for="row in result.declared.filter(d => d.warning)" :key="row.period_key">
            {{ t('reports.submissions.external.declared_result', { period: row.period_key, diff: formatMoney(row.difference, 'CZK') }) }}
          </li>
        </ul>
        <p v-if="result.locked_until" class="text-neutral-600">{{ t('reports.submissions.external.locked_until', { date: formatDate(result.locked_until) }) }}</p>
      </div>
      <p v-if="error" role="alert" class="text-danger-600">{{ error }}</p>
      <DialogActions :actions="actions" />
    </div>
  </Modal>
</template>
