<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { portfolioAgendasApi, type AgendaCompany, type AgendaManualStatus, type AgendaPeriod } from '@/api/portfolioAgendas'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import Modal from '@/components/ui/Modal.vue'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import DateInput from '@/components/ui/DateInput.vue'
import { formatDate, formatMoneyWhole } from '@/composables/useFormat'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import PortfolioAgendaPayment from './PortfolioAgendaPayment.vue'

const props = defineProps<{ company: AgendaCompany; code: string; period: AgendaPeriod }>()
const emit = defineEmits<{ close: []; saved: []; open: [path: string] }>()
const { t, te } = useI18n()
const status = ref<AgendaManualStatus | ''>(props.period.manual_status ?? '')
const override = ref(props.period.deadline_override ?? '')
const reason = ref(props.period.deadline_reason ?? '')
const note = ref(props.period.note ?? '')
const busy = ref(false)
const error = ref('')
const form = ref<HTMLFormElement | null>(null)
const id = useId()
const input = 'w-full min-w-0 px-3 py-2 rounded-md border border-neutral-300 bg-surface text-sm focus:ring-2 focus:ring-primary-500/20'
const statuses = ['waiting', 'in_progress', 'ready', 'submitted', 'done'] as const

async function save() {
  if (!props.company.can_edit || busy.value || !form.value?.reportValidity()) return
  if (override.value && !reason.value.trim()) {
    error.value = t('portfolio.agendas.errors.agenda_deadline_invalid')
    return
  }
  busy.value = true
  error.value = ''
  try {
    await portfolioAgendasApi.savePeriod(props.company.id, props.code, {
      period_start: props.period.start, cadence: props.period.cadence, manual_status: status.value || null,
      deadline_override: override.value || null, deadline_reason: reason.value.trim() || null,
      note: note.value.trim() || null, row_version: props.period.row_version,
    })
    emit('saved')
  } catch (e) {
    const key = `portfolio.agendas.errors.${apiErrorCode(e)}`
    error.value = te(key) ? t(key) : apiErrorMessage(e)
  } finally {
    busy.value = false
  }
}

function close() { if (!busy.value) emit('close') }

const links = computed(() => {
  const { source_link: source, agenda_link: agenda } = props.period
  const items = agenda ? [{ key: 'agenda', path: agenda, label: t('portfolio.agendas.open_agenda', { agenda: t(`portfolio.agendas.catalog.${props.code}`) }) }] : []
  if (source && source !== agenda) items.unshift({ key: 'source', path: source, label: t('portfolio.agendas.open_source') })
  return items
})

const actions = computed<DialogAction[]>(() => [
  { key: 'dismiss', icon: 'x', label: t('common.close'), disabled: busy.value, run: close },
  { key: 'save-period', icon: 'check', label: t('common.save'), tier: 'primary', show: props.company.can_edit, disabled: busy.value, loading: busy.value, run: save },
])
</script>

<template>
  <Modal :title="t(`portfolio.agendas.catalog.${code}`)" width-class="max-w-lg" @close="close">
    <form ref="form" class="grid gap-4" data-test="agenda-period-dialog" @submit.prevent="save">
      <div class="break-words text-sm text-neutral-700">
        <p class="font-semibold">{{ company.name }}</p>
        <p>{{ formatDate(period.start) }} – {{ formatDate(period.end) }}</p>
        <p class="mt-1 text-xs text-neutral-600" data-test="agenda-period-origin">
          <strong>{{ t(period.default_reason ? 'portfolio.agendas.rule_automatic' : 'portfolio.agendas.rule_custom') }}</strong>
          <template v-if="period.default_reason"> · {{ t(`portfolio.agendas.default_reasons.${period.default_reason}`) }}</template>
        </p>
      </div>
      <dl class="grid grid-cols-1 gap-3 rounded-lg bg-neutral-50 p-3 text-sm sm:grid-cols-2">
        <div>
          <dt class="text-neutral-500">{{ t('portfolio.agendas.source_status') }}</dt>
          <dd class="break-words font-medium">{{ period.source_status ? t(`portfolio.agendas.source.${period.source_status}`) : t('portfolio.agendas.no_source') }}</dd>
          <dd v-if="period.source_at" class="text-xs text-neutral-600">{{ formatDate(period.source_at.slice(0, 10)) }}</dd>
          <dd v-if="period.source_count !== null" class="text-xs text-neutral-600">{{ t('portfolio.agendas.booking_count', { n: period.source_count }) }}</dd>
        </div>
        <div>
          <dt class="text-neutral-500">{{ t('portfolio.agendas.computed_deadline') }}</dt>
          <dd class="font-medium">{{ period.computed_deadline ? formatDate(period.computed_deadline) : t('portfolio.agendas.no_deadline') }}</dd>
        </div>
      </dl>
      <div v-if="period.payment" class="space-y-1 text-sm" data-test="agenda-payment">
        <p class="text-neutral-500">{{ t('portfolio.agendas.payment_title') }}</p>
        <PortfolioAgendaPayment :period="period" :disabled="busy" @open="emit('open', $event)" />
        <p class="text-xs text-neutral-600">
          {{ t(`portfolio.agendas.payment_hint.${period.payment.status}`) }}
          <template v-if="period.payment.due_on">{{ t('portfolio.agendas.payment_due', { date: formatDate(period.payment.due_on) }) }}.</template>
          <template v-if="period.payment.paid_at">{{ t('portfolio.agendas.payment_paid', { date: formatDate(period.payment.paid_at), amount: formatMoneyWhole(period.payment.paid_amount) }) }}.</template>
        </p>
      </div>
      <div v-if="links.length" class="flex flex-wrap gap-1.5">
        <button v-for="link in links" :key="link.key" type="button" :class="btnOutlineSm('neutral')" :disabled="busy" :data-action="link.key" @click="emit('open', link.path)">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.link" /></svg>
          {{ link.label }}
        </button>
      </div>
      <div>
        <label :for="`${id}-status`" class="mb-1 block text-sm font-medium">{{ t('portfolio.agendas.manual_status') }}</label>
        <select :id="`${id}-status`" v-model="status" :disabled="!company.can_edit || busy" :class="input" data-test="agenda-manual-status">
          <option value="">{{ t('portfolio.agendas.no_manual_status') }}</option>
          <option v-for="s in statuses" :key="s" :value="s">{{ t(`portfolio.agendas.manual.${s}`) }}</option>
        </select>
      </div>
      <div>
        <label :for="`${id}-deadline`" class="mb-1 block text-sm font-medium">{{ t('portfolio.agendas.override_deadline') }}</label>
        <DateInput :id="`${id}-deadline`" v-model="override" :disabled="!company.can_edit || busy"
          data-test="agenda-override-date" :class="input" />
      </div>
      <div v-if="override">
        <label :for="`${id}-reason`" class="mb-1 block text-sm font-medium">{{ t('portfolio.agendas.deadline_reason') }}</label>
        <input :id="`${id}-reason`" v-model="reason" :disabled="!company.can_edit || busy" :class="input" maxlength="255" data-test="agenda-override-reason">
      </div>
      <div>
        <label :for="`${id}-note`" class="mb-1 block text-sm font-medium">{{ t('portfolio.agendas.note') }}</label>
        <textarea :id="`${id}-note`" v-model="note" :disabled="!company.can_edit || busy" :class="input" maxlength="1000" rows="2" />
      </div>
      <p v-if="error" role="alert" class="rounded-md bg-danger-50 p-2 text-sm text-danger-700">{{ error }}</p>
    </form>
    <DialogActions :actions="actions" />
  </Modal>
</template>
