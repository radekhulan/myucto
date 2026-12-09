<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  internalDocumentSchedulesApi,
  type InternalDocumentSchedule, type RecurringCandidate, type ScheduleFrequency, type ScheduleMode,
} from '@/api/internalDocuments'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { formatDate } from '@/composables/useFormat'
import Modal from '@/components/ui/Modal.vue'
import DateInput from '@/components/ui/DateInput.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'

/**
 * Založení nebo úprava opakování interního dokladu. Zdrojem šablony je buď existující
 * doklad (`source`), nebo návrh z deníku (`candidate`); při úpravě (`schedule`) se mění
 * jen název, den, konec a režim (četnost a začátek drží pořadí už vytvořených dokladů).
 */
const props = defineProps<{
  schedule?: InternalDocumentSchedule | null
  source?: { id: number; title: string; document_date: string } | null
  candidate?: RecurringCandidate | null
}>()
const emit = defineEmits<{ (e: 'close'): void; (e: 'saved', schedule: InternalDocumentSchedule): void }>()

const { t } = useI18n()
const auth = useAuthStore()
const toast = useToast()
const saving = ref(false)
const error = ref('')
const preview = ref<{ date: string; title: string }[]>([])
const canPost = computed(() => auth.canWrite('accounting.journal.post'))
const editing = computed(() => !!props.schedule)

function nextMonthStart(date: string): string {
  const [y, m] = date.split('-').map(Number)
  const next = new Date(Date.UTC(y, m, 1))
  return next.toISOString().slice(0, 10)
}
function dayOf(date: string): number {
  const day = Number(date.slice(8, 10))
  return day >= 28 ? 31 : day
}

const form = reactive({
  name: props.schedule?.name ?? props.candidate?.label ?? props.source?.title ?? '',
  frequency: (props.schedule?.frequency ?? 'monthly') as ScheduleFrequency,
  day_of_month: props.schedule?.day_of_month ?? props.candidate?.day_of_month
    ?? (props.source ? dayOf(props.source.document_date) : 31),
  starts_on: props.schedule?.starts_on
    ?? nextMonthStart(props.candidate?.last_entry_date ?? props.source?.document_date ?? new Date().toISOString().slice(0, 10)),
  ends_on: props.schedule?.ends_on ?? '',
  mode: (props.schedule?.mode ?? 'draft') as ScheduleMode,
  title_sync_period: true,
})

const templateTitle = computed(() => props.schedule?.template.title ?? props.candidate?.label ?? props.source?.title ?? form.name)

let previewTimer: ReturnType<typeof setTimeout> | null = null
let previewRequest = 0
watch(() => [form.frequency, form.day_of_month, form.starts_on, form.ends_on, form.title_sync_period], () => {
  if (previewTimer) clearTimeout(previewTimer)
  previewTimer = setTimeout(() => void loadPreview(), 250)
}, { immediate: true })
onBeforeUnmount(() => { previewRequest++; if (previewTimer) clearTimeout(previewTimer) })

async function loadPreview() {
  if (!form.starts_on || !(form.day_of_month >= 1 && form.day_of_month <= 31)) { preview.value = []; return }
  const request = ++previewRequest
  try {
    const items = await internalDocumentSchedulesApi.preview({
      frequency: form.frequency, day_of_month: form.day_of_month, starts_on: form.starts_on,
      ends_on: form.ends_on || null, title: templateTitle.value,
      ...(props.schedule
        ? { title_template: props.schedule.template.title_template ?? null, title_sync_period: !!props.schedule.template.title_sync_period }
        : { title_sync_period: form.title_sync_period }),
    })
    if (request === previewRequest) preview.value = items
  } catch {
    if (request === previewRequest) preview.value = []
  }
}

async function save() {
  if (saving.value) return
  saving.value = true
  error.value = ''
  try {
    let saved: InternalDocumentSchedule
    if (props.schedule) {
      saved = await internalDocumentSchedulesApi.update(props.schedule.id, {
        name: form.name, day_of_month: form.day_of_month, ends_on: form.ends_on || null, mode: form.mode,
      })
    } else {
      saved = await internalDocumentSchedulesApi.create({
        name: form.name,
        frequency: form.frequency,
        day_of_month: form.day_of_month,
        starts_on: form.starts_on,
        ends_on: form.ends_on || null,
        mode: form.mode,
        ...(props.source ? { source_document_id: props.source.id, title_sync_period: form.title_sync_period } : {}),
        ...(props.candidate ? {
          template: { kind: 'other', title: props.candidate.label, lines: props.candidate.lines, title_sync_period: form.title_sync_period },
        } : {}),
      })
    }
    toast.success(t(editing.value ? 'internal_documents.schedules.updated' : 'internal_documents.schedules.created'))
    emit('saved', saved)
  } catch (e: any) {
    const code = e?.response?.data?.error?.code as string | undefined
    const key = code ? `internal_documents.schedules.error.${code}` : ''
    error.value = key && t(key) !== key ? t(key) : (e?.response?.data?.error?.message || t('common.error'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <Modal :title="t(editing ? 'internal_documents.schedules.edit_title' : 'internal_documents.schedules.create_title')" width-class="max-w-xl" @close="emit('close')">
    <form id="internal-document-schedule" class="space-y-4" data-test="schedule-form" @submit.prevent="save">
      <p class="text-sm text-neutral-600">
        <template v-if="candidate">{{ t('internal_documents.schedules.from_candidate', { label: candidate.label, months: candidate.run }) }}</template>
        <template v-else-if="source">{{ t('internal_documents.schedules.from_document', { title: source.title }) }}</template>
        <template v-else>{{ t('internal_documents.schedules.edit_hint') }}</template>
      </p>
      <label class="block text-sm font-medium">{{ t('internal_documents.schedules.name') }}
        <input v-model="form.name" type="text" maxlength="190" data-test="schedule-name"
          class="mt-1 block h-9 w-full rounded-md border border-neutral-300 bg-surface px-2" />
      </label>
      <div class="grid gap-3 sm:grid-cols-2">
        <label class="block text-sm font-medium">{{ t('internal_documents.schedules.frequency') }}
          <select v-model="form.frequency" :disabled="editing" data-test="schedule-frequency"
            class="mt-1 block h-9 w-full rounded-md border border-neutral-300 bg-surface px-2 disabled:bg-neutral-50">
            <option value="monthly">{{ t('internal_documents.schedules.frequency_monthly') }}</option>
            <option value="quarterly">{{ t('internal_documents.schedules.frequency_quarterly') }}</option>
            <option value="yearly">{{ t('internal_documents.schedules.frequency_yearly') }}</option>
          </select>
        </label>
        <label class="block text-sm font-medium">{{ t('internal_documents.schedules.day_of_month') }}
          <input v-model.number="form.day_of_month" type="number" min="1" max="31" data-test="schedule-day"
            class="mt-1 block h-9 w-full rounded-md border border-neutral-300 bg-surface px-2 tabular-nums" />
          <span class="mt-0.5 block text-xs font-normal text-neutral-500">{{ t('internal_documents.schedules.day_hint') }}</span>
        </label>
        <label class="block text-sm font-medium">{{ t('internal_documents.schedules.starts_on') }}
          <DateInput v-model="form.starts_on" :disabled="editing" class="mt-1 block h-9 w-full rounded-md border border-neutral-300 px-2" />
        </label>
        <label class="block text-sm font-medium">{{ t('internal_documents.schedules.ends_on') }}
          <DateInput v-model="form.ends_on" class="mt-1 block h-9 w-full rounded-md border border-neutral-300 px-2" />
          <span class="mt-0.5 block text-xs font-normal text-neutral-500">{{ t('internal_documents.schedules.ends_hint') }}</span>
        </label>
      </div>
      <fieldset class="space-y-1.5">
        <legend class="text-sm font-medium">{{ t('internal_documents.schedules.mode') }}</legend>
        <label class="flex items-start gap-2 text-sm">
          <input v-model="form.mode" type="radio" value="draft" class="mt-0.5" data-test="schedule-mode-draft" />
          <span>{{ t('internal_documents.schedules.mode_draft') }}</span>
        </label>
        <label class="flex items-start gap-2 text-sm" :class="{ 'text-neutral-400': !canPost }">
          <input v-model="form.mode" type="radio" value="post" :disabled="!canPost" class="mt-0.5" data-test="schedule-mode-post" />
          <span>{{ t('internal_documents.schedules.mode_post') }}</span>
        </label>
      </fieldset>
      <label v-if="!schedule" class="flex items-center gap-2 text-sm">
        <input v-model="form.title_sync_period" type="checkbox" />
        {{ t('internal_documents.schedules.title_sync_period') }}
      </label>
      <div v-if="preview.length" class="rounded-md border border-neutral-200 bg-neutral-50 p-3 text-sm" data-test="schedule-preview">
        <div class="mb-1 text-xs font-medium text-neutral-500">{{ t('internal_documents.schedules.preview') }}</div>
        <ul class="space-y-0.5">
          <li v-for="p in preview" :key="p.date" class="flex gap-3">
            <span class="w-24 shrink-0 tabular-nums">{{ formatDate(p.date) }}</span>
            <span class="truncate">{{ p.title }}</span>
          </li>
        </ul>
      </div>
      <p v-if="error" class="rounded-md border border-danger-500/40 bg-danger-50 p-3 text-sm text-danger-700">{{ error }}</p>
    </form>
    <template #footer>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" :class="[btnOutline('neutral'), 'whitespace-nowrap']" @click="emit('close')">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
        <button type="submit" form="internal-document-schedule" :disabled="saving" data-test="schedule-save" :class="[btnFilled('primary'), 'whitespace-nowrap']">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
          {{ t(saving ? 'common.saving' : 'common.save') }}
        </button>
      </div>
    </template>
  </Modal>
</template>
