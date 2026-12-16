<script setup lang="ts">
import { computed, onMounted, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { payrollApi, type PayrollDeclarationSignatureDateCandidate } from '@/api/payroll'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import DateInput from '@/components/ui/DateInput.vue'
import Modal from '@/components/ui/Modal.vue'
import { btnFilled, btnOutline, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { formatDate } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { isCalendarIsoDate } from '@/utils/date'
import { todayIso } from './payrollPaymentDate'

const props = defineProps<{ period?: string }>()
const emit = defineEmits<{ close: [], applied: [] }>()
const { t } = useI18n()
const toast = useToast()
const today = todayIso()
const formId = useId()
const form = ref<HTMLFormElement | null>(null)

interface EditableRow extends PayrollDeclarationSignatureDateCandidate {
  signedOn: string
  selected: boolean
  lateConfirmed: boolean
}

const rows = ref<EditableRow[]>([])
const pageCursors = ref<(number | undefined)[]>([undefined])
const nextAfterId = ref<number | null>(null)
const loading = ref(false)
const saving = ref(false)
const loadError = ref('')
const saveError = ref('')
const stale = ref(false)
const confirmed = ref(false)
const selectedRows = computed(() => rows.value.filter(row => row.selected))
const allSelected = computed(() => rows.value.length > 0 && rows.value.every(row => row.selected))
const canSave = computed(() => !loading.value && !saving.value && !stale.value && confirmed.value
  && selectedRows.value.length > 0 && selectedRows.value.every(row =>
    isCalendarIsoDate(row.signedOn) && row.signedOn <= today && (!signedLate(row) || row.lateConfirmed),
  ))

function signedLate(row: EditableRow): boolean {
  return isCalendarIsoDate(row.signedOn) && row.signedOn.slice(0, 7) > row.effective_from.slice(0, 7)
}

function updateDate(row: EditableRow, value: string) {
  row.signedOn = value
  row.lateConfirmed = false
  confirmed.value = false
}

function toggleRow(row: EditableRow, event: Event) {
  row.selected = (event.target as HTMLInputElement).checked
  confirmed.value = false
}

function toggleAll(event: Event) {
  const checked = (event.target as HTMLInputElement).checked
  for (const row of rows.value) row.selected = checked
  confirmed.value = false
}

async function load(cursors: (number | undefined)[] = pageCursors.value) {
  loading.value = true
  loadError.value = ''
  saveError.value = ''
  stale.value = false
  try {
    const page = await payrollApi.declarationSignatureDates({
      period: props.period,
      after_id: cursors.at(-1),
    })
    rows.value = page.items.map(row => ({
      ...row,
      signedOn: row.suggested_signed_on,
      selected: false,
      lateConfirmed: false,
    }))
    pageCursors.value = cursors
    nextAfterId.value = page.next_after_id
    confirmed.value = false
  } catch (error) {
    loadError.value = apiErrorMessage(error, t('payroll.declaration_signature_dates.load_failed'))
  } finally {
    loading.value = false
  }
}

async function save() {
  if (!canSave.value || form.value?.checkValidity() === false) return
  saving.value = true
  saveError.value = ''
  try {
    const result = await payrollApi.saveDeclarationSignatureDates(selectedRows.value.map(row => ({
      id: row.id,
      row_version: row.row_version,
      signed_on: row.signedOn,
      ...(signedLate(row) ? { acknowledge_late_signature: row.lateConfirmed } : {}),
    })))
    toast.success(t('payroll.declaration_signature_dates.saved', { count: result.updated }))
    emit('applied')
    await load([undefined])
  } catch (error) {
    stale.value = apiErrorCode(error) === 'stale_row_version'
    saveError.value = stale.value
      ? t('payroll.declaration_signature_dates.stale')
      : apiErrorMessage(error, t('payroll.declaration_signature_dates.save_failed'))
  } finally {
    saving.value = false
  }
}

onMounted(() => { void load() })
</script>

<template>
  <Modal :title="t('payroll.declaration_signature_dates.title')" width-class="max-w-3xl" @close="!saving && emit('close')">
    <form :id="formId" ref="form" class="space-y-4" :aria-busy="loading || saving"
      data-test="declaration-signature-dates-dialog" @submit.prevent="save">
      <p class="text-sm text-neutral-700">{{ t('payroll.declaration_signature_dates.intro') }}</p>
      <p v-if="loading" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
      <p v-else-if="loadError" role="alert" class="text-sm text-danger-700">{{ loadError }}</p>
      <p v-else-if="rows.length === 0" class="text-sm text-neutral-600">{{ t('payroll.declaration_signature_dates.empty') }}</p>
      <template v-else>
        <div class="overflow-x-auto rounded-lg border border-neutral-200">
          <table class="w-full text-left text-sm">
            <thead class="bg-neutral-50 text-xs font-medium text-neutral-700">
              <tr>
                <th scope="col" class="p-3">
                  <input
                    type="checkbox" class="h-4 w-4 accent-primary-600" :checked="allSelected"
                    :aria-label="t('payroll.declaration_signature_dates.select_all')" :disabled="saving"
                    @change="toggleAll"
                  >
                </th>
                <th scope="col" class="p-3">{{ t('payroll.declaration_signature_dates.person') }}</th>
                <th scope="col" class="p-3">{{ t('payroll.declaration_signature_dates.number') }}</th>
                <th scope="col" class="p-3">{{ t('payroll.declaration_signature_dates.effective') }}</th>
                <th scope="col" class="p-3">{{ t('payroll.declaration_signature_dates.signed_on') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-200">
              <tr v-for="row in rows" :key="row.id" class="align-top">
                <td class="p-3">
                  <input
                    :checked="row.selected" type="checkbox" class="h-4 w-4 accent-primary-600" :disabled="saving"
                    :aria-label="t('payroll.declaration_signature_dates.select_person', { name: row.full_name, date: formatDate(row.effective_from) })"
                    :data-test="`declaration-signature-select-${row.id}`" @change="toggleRow(row, $event)"
                  >
                </td>
                <th scope="row" class="p-3 font-medium">{{ row.full_name }}</th>
                <td class="p-3">{{ row.employee_number || '–' }}</td>
                <td class="p-3 whitespace-nowrap">
                  {{ formatDate(row.effective_from) }} - {{ row.effective_to ? formatDate(row.effective_to) : t('payroll.declaration_signature_dates.open_ended') }}
                </td>
                <td class="min-w-40 p-3">
                  <DateInput
                    :model-value="row.signedOn" :max="today" :disabled="saving || !row.selected"
                    :aria-label="t('payroll.declaration_signature_dates.date_for', { name: row.full_name, date: formatDate(row.effective_from) })"
                    :data-test="`declaration-signature-date-${row.id}`" class="h-9 w-36 rounded-md border border-neutral-300 px-2"
                    required @update:model-value="updateDate(row, $event)"
                  />
                  <label v-if="row.selected && signedLate(row)" class="mt-2 flex items-start gap-2 text-xs text-warning-800">
                    <input
                      v-model="row.lateConfirmed" type="checkbox" class="mt-0.5 h-4 w-4 shrink-0 accent-primary-600"
                      :disabled="saving" :data-test="`declaration-signature-late-${row.id}`"
                    >
                    <span>{{ t('payroll.declaration_signature_dates.late_confirmation') }}</span>
                  </label>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-if="pageCursors.length > 1 || nextAfterId !== null" class="flex flex-wrap items-center justify-between gap-2">
          <button type="button" :class="btnOutlineSm('neutral')" :disabled="saving || pageCursors.length < 2"
            @click="load(pageCursors.slice(0, -1))">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
            {{ t('payroll.declaration_signature_dates.previous') }}
          </button>
          <button type="button" :class="btnOutlineSm('neutral')" :disabled="saving || nextAfterId === null"
            @click="nextAfterId !== null && load([...pageCursors, nextAfterId])">
            {{ t('payroll.declaration_signature_dates.next') }}
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
          </button>
        </div>
        <label class="flex items-start gap-2 text-sm text-neutral-800">
          <input v-model="confirmed" type="checkbox" class="mt-0.5 h-4 w-4 shrink-0 accent-primary-600"
            :disabled="saving || selectedRows.length === 0" data-test="declaration-signature-confirm">
          <span>{{ t('payroll.declaration_signature_dates.confirmation') }}</span>
        </label>
      </template>
      <p v-if="saveError" role="alert" class="text-sm text-danger-700">{{ saveError }}</p>
    </form>

    <template #footer>
      <button type="button" :class="btnOutline('neutral')" :disabled="saving" @click="emit('close')">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
        {{ t('common.close') }}
      </button>
      <button v-if="loadError || stale" type="button" :class="btnOutline('warning')" :disabled="loading || saving" @click="load()">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
        {{ t('payroll.declaration_signature_dates.reload') }}
      </button>
      <button v-else type="submit" :form="formId" :class="btnFilled('success')" :disabled="!canSave" data-test="declaration-signature-dates-submit">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
        {{ saving ? t('common.saving') : t('payroll.declaration_signature_dates.save', { count: selectedRows.length }) }}
      </button>
    </template>
  </Modal>
</template>
