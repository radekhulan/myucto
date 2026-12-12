<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { portfolioAgendasApi, type AgendaCadence, type AgendaCompany, type AgendaDefinition } from '@/api/portfolioAgendas'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import Modal from '@/components/ui/Modal.vue'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import DateInput from '@/components/ui/DateInput.vue'

const props = defineProps<{ companies: AgendaCompany[]; catalog: AgendaDefinition[]; year: number; month: number | null; initialId?: number }>()
const emit = defineEmits<{ close: []; saved: [] }>()
const { t, te } = useI18n()
const companyId = ref(props.initialId ?? props.companies[0]?.id ?? 0)
const company = computed(() => props.companies.find(c => c.id === companyId.value))
const options = computed(() => props.catalog.filter(item => company.value?.agendas[item.code]))
const code = ref('')
const chosen = computed(() => options.value.find(item => item.code === code.value))
const current = computed(() => company.value?.agendas[code.value]?.rule ?? null)
const cadence = ref<AgendaCadence>('monthly')
const effective = ref('')
const enabled = ref(true)
const reminder = ref(7)
const deadlineDays = ref<number | ''>('')
const busy = ref(false)
const error = ref('')
const form = ref<HTMLFormElement | null>(null)
const id = useId()
const input = 'w-full min-w-0 px-3 py-2 rounded-md border border-neutral-300 bg-surface text-sm focus:ring-2 focus:ring-primary-500/20'

function alignedStart(value: AgendaCadence): string {
  const month = props.month ?? 1
  const start = value === 'yearly' ? 1 : value === 'quarterly' ? Math.floor((month - 1) / 3) * 3 + 1 : month
  return `${props.year}-${String(start).padStart(2, '0')}-01`
}

watch(options, available => {
  if (!available.some(item => item.code === code.value)) code.value = available[0]?.code ?? ''
}, { immediate: true })

watch([companyId, chosen], () => {
  if (!chosen.value) return
  const rule = current.value
  cadence.value = rule?.cadence ?? chosen.value.cadences[0] ?? 'monthly'
  effective.value = rule && (rule.default_reason || (props.month === null && rule.effective_from.startsWith(`${props.year}-`)))
    ? rule.effective_from
    : alignedStart(cadence.value)
  enabled.value = rule?.enabled ?? true
  reminder.value = rule?.reminder_days ?? 7
  deadlineDays.value = rule?.default_deadline_days ?? ''
  error.value = ''
}, { immediate: true })

function changeCadence() { effective.value = alignedStart(cadence.value) }
function close() { if (!busy.value) emit('close') }

async function save() {
  if (!company.value || !chosen.value || busy.value || !form.value?.reportValidity()) return
  busy.value = true
  error.value = ''
  try {
    await portfolioAgendasApi.saveRule(company.value.id, chosen.value.code, {
      cadence: cadence.value, enabled: enabled.value, effective_from: effective.value, reminder_days: Number(reminder.value),
      default_deadline_days: deadlineDays.value === '' ? null : Number(deadlineDays.value),
      row_version: current.value?.effective_from === effective.value ? current.value.row_version : 0,
    })
    emit('saved')
  } catch (e) {
    const key = `portfolio.agendas.errors.${apiErrorCode(e)}`
    error.value = te(key) ? t(key) : apiErrorMessage(e)
  } finally {
    busy.value = false
  }
}

const actions = computed<DialogAction[]>(() => [
  { key: 'dismiss', icon: 'x', label: t('common.close'), disabled: busy.value, run: close },
  { key: 'save-rule', icon: 'check', label: t('common.save'), tier: 'primary', disabled: busy.value || !chosen.value, loading: busy.value, run: save },
])
</script>

<template>
  <Modal :title="t('portfolio.agendas.configure')" width-class="max-w-lg" @close="close">
    <form ref="form" class="grid gap-4" data-test="agenda-config-dialog" @submit.prevent="save">
      <div>
        <label :for="`${id}-company`" class="mb-1 block text-sm font-medium">{{ t('portfolio.agendas.company') }}</label>
        <select :id="`${id}-company`" v-model="companyId" :class="input" :disabled="busy" data-test="agenda-config-company">
          <option v-for="item in companies" :key="item.id" :value="item.id">{{ item.name }}</option>
        </select>
      </div>
      <div>
        <label :for="`${id}-definition`" class="mb-1 block text-sm font-medium">{{ t('portfolio.agendas.agenda') }}</label>
        <select :id="`${id}-definition`" v-model="code" :class="input" :disabled="busy || !options.length" data-test="agenda-config-code">
          <option v-for="item in options" :key="item.code" :value="item.code">{{ t(`portfolio.agendas.catalog.${item.code}`) }}</option>
        </select>
      </div>
      <template v-if="chosen">
        <label class="flex cursor-pointer items-start gap-2 text-sm">
          <input v-model="enabled" type="checkbox" class="mt-0.5" :disabled="busy">
          {{ t('portfolio.agendas.enabled') }}
        </label>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <div>
            <label :for="`${id}-cadence`" class="mb-1 block text-sm font-medium">{{ t('portfolio.agendas.cadence') }}</label>
            <select :id="`${id}-cadence`" v-model="cadence" :class="input" :disabled="busy || !enabled" data-test="agenda-config-cadence" @change="changeCadence">
              <option v-for="item in chosen.cadences" :key="item" :value="item">{{ t(`portfolio.agendas.cadences.${item}`) }}</option>
            </select>
          </div>
          <div>
            <label :for="`${id}-effective`" class="mb-1 block text-sm font-medium">{{ t('portfolio.agendas.effective_from') }}</label>
            <DateInput :id="`${id}-effective`" v-model="effective" required :disabled="busy" :class="input" />
          </div>
        </div>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <div>
            <label :for="`${id}-reminder`" class="mb-1 block text-sm font-medium">{{ t('portfolio.agendas.reminder_days') }}</label>
            <input :id="`${id}-reminder`" v-model="reminder" type="number" min="0" max="60" step="1" required :class="input" :disabled="busy || !enabled">
          </div>
          <div>
            <label :for="`${id}-fallback`" class="mb-1 block text-sm font-medium">{{ t('portfolio.agendas.fallback_days') }}</label>
            <input :id="`${id}-fallback`" v-model="deadlineDays" type="number" min="1" max="365" step="1" :class="input" :disabled="busy || !enabled">
          </div>
        </div>
        <p v-if="current?.default_reason" class="break-words text-xs text-neutral-600" data-test="agenda-default-config">
          <strong>{{ t('portfolio.agendas.rule_automatic') }}</strong> · {{ t(`portfolio.agendas.default_reasons.${current.default_reason}`) }}
          {{ t('portfolio.agendas.rule_override_hint') }}
        </p>
        <p v-else-if="current" class="break-words text-xs text-neutral-600">{{ t('portfolio.agendas.rule_version_hint', { date: current.effective_from }) }}</p>
      </template>
      <p v-if="error" role="alert" class="rounded-md bg-danger-50 p-2 text-sm text-danger-700">{{ error }}</p>
    </form>
    <DialogActions :actions="actions" />
  </Modal>
</template>
