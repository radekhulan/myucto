<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { purchaseCloudSettingsApi, type PurchaseCloudSettings } from '@/api/purchaseCloudSettings'
import { apiErrorMessage } from '@/api/errors'
import { ICONS } from '@/components/ui/buttonStyles'
import { formatDate, formatDateTime } from '@/composables/useFormat'

const props = defineProps<{ state: PurchaseCloudSettings; portal?: boolean }>()
const emit = defineEmits<{ changed: [state: PurchaseCloudSettings] }>()
const { t } = useI18n()

// Rozdělování do firem podle odběratele: jen v aplikaci účetní, ne v portálu klienta.
const distributionBusy = ref(false)
const distributionError = ref('')
async function toggleDistribution(enabled: boolean) {
  if (!props.state.revision) return
  distributionBusy.value = true
  distributionError.value = ''
  try {
    emit('changed', await purchaseCloudSettingsApi.setDistribution(props.state.revision, enabled))
  } catch (e) {
    distributionError.value = apiErrorMessage(e, t('purchase_cloud.distribution_failed'))
  } finally {
    distributionBusy.value = false
  }
}
</script>

<template>
  <section class="space-y-4 rounded-lg border border-neutral-200 bg-surface p-4 sm:p-5">
    <div class="flex flex-wrap items-start justify-between gap-2">
      <div>
        <h2 class="flex items-center gap-2 text-sm font-semibold">
          <svg class="size-5 shrink-0" :class="state.verified_at ? 'text-success-700' : 'text-neutral-500'"
            viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="state.verified_at ? ICONS.checkCircle : ICONS.folderOpen" />
          </svg>
          {{ t(state.verified_at ? 'purchase_cloud.connection_verified' : 'purchase_cloud.connection_saved') }}
        </h2>
        <p v-if="state.verified_at" class="mt-1 text-xs text-neutral-600">
          {{ t('purchase_cloud.verified_time', { time: formatDateTime(state.verified_at) }) }}
        </p>
      </div>
      <span class="rounded-full px-2.5 py-1 text-xs font-medium"
        :class="state.enabled ? 'bg-success-50 text-success-700' : state.paused ? 'bg-warning-50 text-warning-700' : 'bg-neutral-100 text-neutral-700'">
        {{ t(state.enabled ? 'purchase_cloud.enabled' : state.paused ? 'purchase_cloud.paused' : 'purchase_cloud.disabled') }}
      </span>
    </div>
    <dl v-if="state.config" class="grid gap-3 rounded-lg bg-neutral-50 px-3 py-2.5 text-sm sm:grid-cols-2">
      <div class="min-w-0">
        <dt class="text-xs font-medium text-neutral-600">{{ t('purchase_cloud.microsoft.input_folder') }}</dt>
        <dd class="mt-0.5 wrap-anywhere">{{ state.folder_name || t('purchase_cloud.folder_configured') }}</dd>
      </div>
      <div class="min-w-0">
        <dt class="text-xs font-medium text-neutral-600">{{ t('purchase_cloud.microsoft.archive_folder') }}</dt>
        <dd class="mt-0.5 wrap-anywhere">
          {{ state.config.archive ? state.archive_name || t('purchase_cloud.folder_configured') : t('purchase_cloud.no_archive') }}
        </dd>
      </div>
      <div v-if="state.config.import_since" class="min-w-0">
        <dt class="text-xs font-medium text-neutral-600">{{ t('purchase_cloud.since') }}</dt>
        <dd class="mt-0.5">{{ formatDate(state.config.import_since) }}</dd>
      </div>
    </dl>
    <div v-if="!portal && state.revision" data-test="cloud-distribution" class="space-y-1">
      <label class="flex items-start gap-2 text-sm">
        <input type="checkbox" class="mt-0.5 size-4 shrink-0" :checked="!!state.distribute_to_suppliers" :disabled="distributionBusy"
          @change="toggleDistribution(($event.target as HTMLInputElement).checked)">
        <span>
          <span class="font-medium">{{ t('purchase_cloud.distribution') }}</span>
          <span class="block text-xs text-neutral-500">{{ t('purchase_cloud.distribution_hint') }}</span>
        </span>
      </label>
      <p v-if="distributionError" role="alert" class="text-xs text-danger-700">{{ distributionError }}</p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
      <slot />
    </div>
  </section>
</template>
