<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { payrollApi, type PayrollEmploymentJmhzEvidenceOptions, type PayrollSubmissionDetail } from '@/api/payroll'
import { apiErrorMessage } from '@/api/errors'
import Modal from '@/components/ui/Modal.vue'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import { usePayrollLabels } from '@/composables/usePayrollLabels'
import { formatDate, formatUtcDateTime } from '@/composables/useFormat'
import { parseRegzecA1Preview, regzecA1Comparison, regzecA1DisplayValue, regzecA1Label, type RegzecA1Field, type RegzecA1Preview } from './regzecA1Preview'

const props = defineProps<{
  submission: PayrollSubmissionDetail['submission']
  artifact: PayrollSubmissionDetail['artifacts'][number]
  employmentId: number | null
}>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const { submissionStatusLabel } = usePayrollLabels()
const prefix = 'payroll.submissions.queue.regzec_preview'
const label = (key: string, values?: Record<string, unknown>) => t(prefix + '.' + key, values ?? {})
const frozen = ref<RegzecA1Preview | null>(null)
const current = ref<RegzecA1Preview | null>(null)
const options = ref<PayrollEmploymentJmhzEvidenceOptions | null>(null)
const professionNames = ref<Record<string, string>>({})
const sheet = ref<HTMLElement | null>(null)
const loading = ref(true)
const comparing = ref(false)
const error = ref('')
const compareError = ref('')
const printError = ref(false)
const rows = computed(() => frozen.value ? regzecA1Comparison(frozen.value, current.value) : [])
const changed = computed(() => rows.value.filter(row => row.changed).length)
const versionDiffers = computed(() => current.value !== null && frozen.value !== null
  && (frozen.value.form !== current.value.form || frozen.value.version !== current.value.version))

async function loadProfessionName(document: RegzecA1Preview): Promise<void> {
  const code = document.fields.find(field => field.key === 'employment.profession_code')?.value
  if (!code || !/^[0-9]{2,6}$/u.test(code)) return
  try {
    const result = await payrollApi.searchCzIsco(code, 1, document.startOn ?? undefined)
    const exact = result.items.find(item => item.code === code)
    if (exact) professionNames.value[document.form + ':' + code] = exact.label
  } catch {
    // Kód zůstane čitelný i tam, kde číselník není dostupný.
  }
}

onMounted(async () => {
  void payrollApi.employmentJmhzEvidenceOptions()
    .then(result => { options.value = result })
    .catch(() => undefined)
  try {
    const xml = await payrollApi.readSubmissionArtifactXml(props.submission.id, props.artifact.id)
    frozen.value = parseRegzecA1Preview(xml)
    void loadProfessionName(frozen.value)
  } catch (exception) {
    error.value = apiErrorMessage(exception, label('load_failed'))
  } finally {
    loading.value = false
  }
})

async function compare(): Promise<void> {
  if (props.employmentId === null || comparing.value) return
  comparing.value = true
  current.value = null
  compareError.value = ''
  try {
    const result = await payrollApi.previewEmploymentRegistration(
      props.employmentId, props.submission.environment, null, 'full',
    )
    current.value = parseRegzecA1Preview(result.xml)
    void loadProfessionName(current.value)
  } catch (exception) {
    compareError.value = apiErrorMessage(exception, label('compare_failed'))
  } finally {
    comparing.value = false
  }
}

function display(field: RegzecA1Field | null, document: RegzecA1Preview | null): string {
  return field && document ? regzecA1DisplayValue(field, document, t, options.value, professionNames.value) : '–'
}

function printPreview(): void {
  if (!sheet.value) return
  const printWindow = window.open('', '_blank')
  if (!printWindow) {
    printError.value = true
    return
  }
  printError.value = false
  printWindow.opener = null
  const doc = printWindow.document
  doc.title = label('title')
  doc.documentElement.lang = document.documentElement.lang
  const style = doc.createElement('style')
  style.textContent = [
    '@page { size: A4; margin: 15mm; }',
    'body { font: 11pt system-ui, sans-serif; color: #222; }',
    'h2 { font-size: 15pt; } p { margin: 0.3em 0; }',
    'table { width: 100%; border-collapse: collapse; margin-top: 1em; }',
    'td, th { text-align: left; vertical-align: top; border-bottom: 1px solid #ccc; padding: 5px 8px; overflow-wrap: anywhere; }',
    'tr { break-inside: avoid; }',
  ].join('\n')
  doc.head.appendChild(style)
  const content = doc.importNode(sheet.value, true)
  for (const element of content.querySelectorAll('[data-compare-only]')) element.remove()
  doc.body.appendChild(content)
  printWindow.focus()
  printWindow.print()
}

const actions = computed<DialogAction[]>(() => [
  { key: 'regzec-close', label: t('common.close'), icon: 'x', run: () => emit('close') },
  { key: 'regzec-compare', label: label('compare'), icon: 'eye', show: !!frozen.value && props.employmentId !== null,
    disabled: comparing.value, loading: comparing.value, run: compare },
  { key: 'regzec-print', label: label('print'), icon: 'printer', show: !!frozen.value, variant: 'primary', run: printPreview },
])
</script>

<template>
  <Modal :title="label('title')" width-class="max-w-5xl" @close="emit('close')">
    <p v-if="loading" class="text-sm text-neutral-500" role="status">{{ t('common.loading') }}</p>
    <p v-if="error" class="text-sm text-danger-700" role="alert">{{ error }}</p>
    <template v-if="frozen">
      <div ref="sheet">
        <h2 class="font-semibold">{{ label('frozen_title') }}</h2>
        <p class="mt-1 text-sm text-neutral-700">
          {{ label('form', { form: frozen.form, version: frozen.version || '–', id: submission.id }) }}
        </p>
        <p class="mt-1 text-sm text-neutral-700">
          {{ label('assembled', { date: frozen.assembledOn ? formatDate(frozen.assembledOn) : formatUtcDateTime(artifact.created_at) }) }}
          · {{ submissionStatusLabel(submission.status) }}
        </p>
        <p class="mt-1 text-sm">
          {{ label(submission.environment === 'test' ? 'test' : 'production') }} · {{ label('print_note') }}
        </p>
        <p v-if="current" data-compare-only class="mt-2 text-sm" role="status">
          {{ label('changes', { count: changed }) }}
          <span v-if="versionDiffers">{{ label('version_differs', { form: current.form, version: current.version }) }}</span>
        </p>
        <div class="mt-3 overflow-x-auto">
          <table class="w-full text-left text-sm">
            <thead class="bg-neutral-50">
              <tr>
                <th scope="col" class="px-3 py-2">{{ label('field') }}</th>
                <th scope="col" class="px-3 py-2">{{ label('frozen') }}</th>
                <th v-if="current" scope="col" class="px-3 py-2" data-compare-only>{{ label('current') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-200">
              <tr
                v-for="row in rows"
                :key="row.id"
                :class="row.changed ? 'bg-warning-50' : undefined"
                :data-compare-only="row.before === null ? '' : undefined"
                :data-test="row.changed ? 'regzec-field-changed' : undefined"
              >
                <th scope="row" class="px-3 py-2 font-medium">{{ regzecA1Label((row.before ?? row.after)!, t) }}</th>
                <td class="break-words px-3 py-2" data-test="regzec-frozen-value">{{ display(row.before, frozen) }}</td>
                <td v-if="current" class="break-words px-3 py-2" data-compare-only>{{ display(row.after, current) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
      <p v-if="compareError" class="mt-2 text-sm text-danger-700" role="alert">{{ compareError }}</p>
      <p v-if="printError" class="mt-2 text-sm text-danger-700" role="alert">{{ label('print_blocked') }}</p>
    </template>
    <DialogActions :actions="actions" />
  </Modal>
</template>
