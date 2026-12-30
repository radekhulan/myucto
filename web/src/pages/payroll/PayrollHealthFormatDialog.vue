<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  payrollHealthNotificationApi,
  type HealthInsurerChannel,
  type HealthIsdsAttachmentFormat,
} from '@/api/payrollHealthNotifications'
import Modal from '@/components/ui/Modal.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { formatDate } from '@/composables/useFormat'
import { useAuthStore } from '@/stores/auth'
import { usePayrollServerMessage } from './payrollServerMessage'

const emit = defineEmits<{ close: []; saved: [] }>()
const { t } = useI18n()
const auth = useAuthStore()
const { errorMessage } = usePayrollServerMessage()
const prefix = 'payroll.health_notifications.isds_format'

const canWrite = computed(() => auth.canWrite('payroll.submissions'))
const channels = ref<HealthInsurerChannel[]>([])
const loading = ref(true)
const loadError = ref('')
const saving = ref<string | null>(null)
const savedCode = ref<string | null>(null)
const saveError = ref<{ insurer: string; message: string } | null>(null)

const formatLabel = (format: HealthIsdsAttachmentFormat) =>
  format === 'none' ? t('payroll.health_notifications.alternative_route') : t(`${prefix}.${format}`)

function options(channel: HealthInsurerChannel) {
  const choice = channel.isds_attachment_choice
  return (choice?.options ?? []).map(value => ({
    value,
    label: formatLabel(value) + (value === choice?.default ? ` ${t(`${prefix}.default_suffix`)}` : ''),
  }))
}

async function save(channel: HealthInsurerChannel, format: HealthIsdsAttachmentFormat | null) {
  if (!format || format === channel.isds_attachment_choice?.format || saving.value !== null) return
  const code = channel.insurer_code
  saving.value = code
  savedCode.value = null
  saveError.value = null
  try {
    const updated = await payrollHealthNotificationApi.saveIsdsFormat(code, format)
    channels.value = channels.value.map(item => item.insurer_code === code ? updated : item)
    savedCode.value = code
    emit('saved')
  } catch (exception) {
    saveError.value = { insurer: code, message: errorMessage(exception, t(`${prefix}.failed`)) }
  } finally {
    saving.value = null
  }
}

onMounted(async () => {
  try {
    channels.value = Object.values((await payrollHealthNotificationApi.capability()).channels)
  } catch (exception) {
    loadError.value = errorMessage(exception, t(`${prefix}.load_failed`))
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <Modal :title="t(`${prefix}.open`)" width-class="max-w-3xl" @close="emit('close')">
    <p class="text-sm text-neutral-600">{{ t(`${prefix}.intro`) }}</p>
    <div v-if="loading" class="mt-4 h-64 animate-pulse rounded-lg bg-neutral-100" />
    <p v-else-if="loadError" class="mt-4 text-sm text-danger-700" role="alert">{{ loadError }}</p>
    <ul v-else class="mt-4 divide-y divide-neutral-200 border-y border-neutral-200">
      <li
        v-for="channel in channels"
        :key="channel.insurer_code"
        class="grid gap-x-6 gap-y-2 py-3 text-sm sm:grid-cols-2"
        :data-test="`health-format-row-${channel.insurer_code}`"
      >
        <div>
          <p class="font-semibold text-neutral-900">
            {{ [channel.insurer_code, channel.insurer_name].filter(Boolean).join(' - ') }}
          </p>
          <p class="mt-1 text-xs text-neutral-600">{{ channel.note }}</p>
        </div>
        <div>
          <template v-if="channel.isds_attachment_choice">
            <label v-if="canWrite" class="block font-medium text-neutral-700">
              {{ t(`${prefix}.label`) }}
              <SearchableSelect
                :model-value="channel.isds_attachment_choice.format"
                class="mt-1"
                :data-test="`health-isds-format-${channel.insurer_code}`"
                :options="options(channel)"
                :clearable="false"
                :disabled="saving !== null"
                accent="payroll"
                @update:model-value="save(channel, $event as HealthIsdsAttachmentFormat | null)"
              />
            </label>
            <p v-else class="font-medium text-neutral-900">{{ formatLabel(channel.isds_attachment_choice.format) }}</p>
            <p v-if="channel.isds_attachment_choice.from" class="mt-1 text-xs text-warning-800">
              {{ t(`${prefix}.from`, {
                date: formatDate(channel.isds_attachment_choice.from),
                format: formatLabel(channel.isds_attachment_format),
              }) }}
            </p>
          </template>
          <template v-else>
            <p class="font-medium text-neutral-900">
              {{ t(`${prefix}.current`, { format: formatLabel(channel.isds_attachment_format) }) }}
            </p>
            <p class="mt-1 text-xs text-neutral-600">{{ t(`${prefix}.fixed`) }}</p>
          </template>
          <p v-if="savedCode === channel.insurer_code" class="mt-1 text-xs text-success-700" role="status">
            {{ channel.isds_attachment_choice?.from
              ? t(`${prefix}.saved_from`, { date: formatDate(channel.isds_attachment_choice.from) })
              : t(`${prefix}.saved`) }}
          </p>
          <p v-if="saveError?.insurer === channel.insurer_code" class="mt-1 text-xs text-danger-700" role="alert">
            {{ saveError.message }}
          </p>
        </div>
      </li>
    </ul>
  </Modal>
</template>
