<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  internalDocumentSchedulesApi, type InternalDocumentSchedule, type RecurringCandidate,
} from '@/api/internalDocuments'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { formatDate, formatMoney } from '@/composables/useFormat'
import EmptyState from '@/components/ui/EmptyState.vue'
import InternalDocumentScheduleModal from '@/components/accounting/InternalDocumentScheduleModal.vue'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'

/**
 * Záložky Opakování a Návrhy v interních dokladech. Opakování = plány, ze kterých denní
 * úloha vytváří (a případně účtuje) doklady; Návrhy = ruční zápisy deníku, které se
 * opakují aspoň tři měsíce po sobě a jde z nich jedním klikem udělat opakovaný doklad.
 */
const props = defineProps<{ view: 'recurring' | 'offers' }>()
const emit = defineEmits<{ (e: 'offers', count: number): void; (e: 'generated'): void }>()

const { t } = useI18n()
const auth = useAuthStore()
const toast = useToast()
const loading = ref(false)
const schedules = ref<InternalDocumentSchedule[]>([])
const candidates = ref<RecurringCandidate[]>([])
const busyId = ref<number | string | null>(null)
const editing = ref<InternalDocumentSchedule | null>(null)
const fromCandidate = ref<RecurringCandidate | null>(null)
const canWrite = computed(() => auth.canWrite('accounting.journal.write'))
const canPost = computed(() => auth.canWrite('accounting.journal.post'))

function errorMessage(e: any): string {
  const code = e?.response?.data?.error?.code as string | undefined
  const key = code ? `internal_documents.schedules.error.${code}` : ''
  if (key && t(key) !== key) return t(key)
  return e?.response?.data?.error?.message || t('common.error')
}

async function load() {
  loading.value = true
  try {
    if (props.view === 'recurring') {
      schedules.value = await internalDocumentSchedulesApi.list()
    } else {
      candidates.value = await internalDocumentSchedulesApi.candidates()
      emit('offers', candidates.value.length)
    }
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}

function frequencyText(s: InternalDocumentSchedule): string {
  return t(`internal_documents.schedules.every_${s.frequency}`, {
    day: s.day_of_month === 31 ? t('internal_documents.schedules.last_day') : t('internal_documents.schedules.day_n', { n: s.day_of_month }),
  })
}

function accountsText(c: RecurringCandidate): string {
  return c.accounts.map(a => `${a.side === 'debit' ? t('internal_documents.schedules.side_debit') : t('internal_documents.schedules.side_credit')} ${a.account_code}`).join(' · ')
}

async function generate(s: InternalDocumentSchedule) {
  if (busyId.value !== null) return
  busyId.value = s.id
  try {
    const result = await internalDocumentSchedulesApi.generate(s.id)
    if (result.errors.length) toast.error(t('internal_documents.schedules.generated_with_errors', { error: result.errors[0] }))
    else toast.success(t('internal_documents.schedules.generated', { count: result.created_ids.length, posted: result.posted_ids.length }))
    emit('generated')
    await load()
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function toggle(s: InternalDocumentSchedule) {
  if (busyId.value !== null) return
  busyId.value = s.id
  try {
    await internalDocumentSchedulesApi.update(s.id, { status: s.status === 'active' ? 'paused' : 'active' })
    await load()
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function remove(s: InternalDocumentSchedule) {
  if (busyId.value !== null || !window.confirm(t('internal_documents.schedules.confirm_delete', { name: s.name }))) return
  busyId.value = s.id
  try {
    await internalDocumentSchedulesApi.remove(s.id)
    toast.success(t('common.deleted'))
    await load()
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function dismiss(c: RecurringCandidate) {
  if (busyId.value !== null) return
  busyId.value = c.signature
  try {
    await internalDocumentSchedulesApi.dismissCandidate(c.signature)
    await load()
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function onSaved() {
  editing.value = null
  fromCandidate.value = null
  await load()
}

watch(() => props.view, () => void load())
onMounted(() => void load())
defineExpose({ load })
</script>

<template>
  <div>
    <div v-if="loading" class="py-12 text-center text-sm text-neutral-500">{{ t('common.loading') }}</div>

    <template v-else-if="view === 'recurring'">
      <EmptyState v-if="!schedules.length" dense accent="primary" icon="cycle" :title="t('internal_documents.schedules.empty')"
        :message="t('internal_documents.schedules.empty_hint')" />
      <div v-else class="space-y-2" data-test="schedule-list">
        <div v-for="s in schedules" :key="s.id" class="rounded-lg border border-neutral-200 bg-surface p-3" data-test="schedule-row">
          <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
              <div class="font-medium">{{ s.name }}</div>
              <div class="text-xs text-neutral-500">
                {{ frequencyText(s) }} · {{ t('internal_documents.schedules.since', { date: formatDate(s.starts_on) }) }}
                <span v-if="s.ends_on"> · {{ t('internal_documents.schedules.until', { date: formatDate(s.ends_on) }) }}</span>
                · {{ t(`internal_documents.schedules.mode_short_${s.mode}`) }}
              </div>
              <div class="mt-1 text-sm">
                <span v-if="s.status === 'paused'" class="rounded bg-neutral-100 px-2 py-0.5 text-xs font-medium text-neutral-600">{{ t('internal_documents.schedules.paused') }}</span>
                <span v-else-if="s.finished" class="rounded bg-neutral-100 px-2 py-0.5 text-xs font-medium text-neutral-600">{{ t('internal_documents.schedules.finished') }}</span>
                <span v-else-if="s.next_on">{{ t('internal_documents.schedules.next', { date: formatDate(s.next_on), title: s.next_title }) }}</span>
              </div>
              <p v-if="s.last_error" class="mt-1 rounded bg-danger-50 px-2 py-1 text-xs text-danger-700" data-test="schedule-error">
                {{ t('internal_documents.schedules.last_error', { error: s.last_error }) }}
              </p>
            </div>
            <div class="text-right">
              <div class="font-semibold tabular-nums">{{ formatMoney(s.amount) }}</div>
              <div class="text-xs text-neutral-500">{{ t('internal_documents.schedules.created_count', { count: s.occurrence_count ?? 0 }) }}</div>
            </div>
          </div>
          <div v-if="canWrite" class="mt-3 flex flex-wrap gap-1.5 border-t border-neutral-100 pt-2">
            <button v-if="s.status === 'active' && !s.finished && (s.mode === 'draft' || canPost)" type="button" :disabled="busyId !== null"
              :class="btnOutlineSm('primary')" data-test="schedule-generate" @click="generate(s)">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.play" /></svg>
              {{ t('internal_documents.schedules.generate') }}
            </button>
            <button type="button" :disabled="busyId !== null" :class="btnOutlineSm('neutral')" @click="editing = s">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
              {{ t('common.edit') }}
            </button>
            <button type="button" :disabled="busyId !== null" :class="btnOutlineSm('neutral')" @click="toggle(s)">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="s.status === 'active' ? ICONS.pause : ICONS.play" /></svg>
              {{ t(s.status === 'active' ? 'internal_documents.schedules.pause' : 'internal_documents.schedules.resume') }}
            </button>
            <button type="button" :disabled="busyId !== null" :class="btnOutlineSm('danger')" @click="remove(s)">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
              {{ t('common.delete') }}
            </button>
          </div>
        </div>
      </div>
    </template>

    <template v-else>
      <EmptyState v-if="!candidates.length" dense accent="success" icon="check" :title="t('internal_documents.schedules.offers_empty')"
        :message="t('internal_documents.schedules.offers_empty_hint')" />
      <div v-else class="space-y-2" data-test="offer-list">
        <p class="text-sm text-neutral-600">{{ t('internal_documents.schedules.offers_intro') }}</p>
        <div v-for="c in candidates" :key="c.signature" class="rounded-lg border border-neutral-200 bg-surface p-3" data-test="offer-row">
          <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
              <div class="font-medium">{{ c.label }}</div>
              <div class="font-mono text-xs text-neutral-500">{{ accountsText(c) }}</div>
              <div class="mt-1 text-xs text-neutral-500">
                {{ t('internal_documents.schedules.offer_months', { count: c.run, from: c.months[0], to: c.months[c.months.length - 1] }) }}
                · <RouterLink :to="{ name: 'accounting-journal', query: { entry_id: String(c.last_entry_id) } }" class="text-primary-600 hover:underline">
                  {{ t('internal_documents.schedules.offer_last', { date: formatDate(c.last_entry_date) }) }}
                </RouterLink>
              </div>
            </div>
            <div class="text-right">
              <div class="font-semibold tabular-nums">{{ formatMoney(c.last_amount) }}</div>
              <div v-if="c.amount_varies" class="text-xs text-warning-700">{{ t('internal_documents.schedules.amount_varies') }}</div>
            </div>
          </div>
          <div v-if="canWrite" class="mt-3 flex flex-wrap gap-1.5 border-t border-neutral-100 pt-2">
            <button type="button" :disabled="busyId !== null" :class="btnOutlineSm('primary')" data-test="offer-create" @click="fromCandidate = c">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
              {{ t('internal_documents.schedules.make_recurring') }}
            </button>
            <button type="button" :disabled="busyId !== null" :class="btnOutlineSm('neutral')" data-test="offer-dismiss" @click="dismiss(c)">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
              {{ t('internal_documents.schedules.dismiss') }}
            </button>
          </div>
        </div>
      </div>
    </template>

    <InternalDocumentScheduleModal v-if="editing" :schedule="editing" @close="editing = null" @saved="onSaved" />
    <InternalDocumentScheduleModal v-if="fromCandidate" :candidate="fromCandidate" @close="fromCandidate = null" @saved="onSaved" />
  </div>
</template>
