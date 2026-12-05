<script setup lang="ts">
import { onMounted, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import { preferencesApi } from '@/api/preferences'
import ToggleSwitch from '@/components/ui/ToggleSwitch.vue'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { useToast } from '@/composables/useToast'

const PREF_KEY = 'notifications.company_messages_email'

const { t } = useI18n()
const toast = useToast()
const saved = ref<boolean | null>(null)
const enabled = ref(true)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const descriptionId = useId()

async function load() {
  loading.value = true
  error.value = ''
  try {
    const preference = await preferencesApi.getCompanyMessageEmail()
    enabled.value = saved.value = preference?.enabled ?? true
  } catch (e) {
    error.value = apiErrorMessage(e, t('auth.notifications.load_error'))
  } finally {
    loading.value = false
  }
}

async function save() {
  if (saved.value === null || enabled.value === saved.value || saving.value) return
  saving.value = true
  error.value = ''
  try {
    const preference = await preferencesApi.putPreferenceKey(PREF_KEY, { enabled: enabled.value })
    enabled.value = saved.value = preference.enabled
    toast.success(t('auth.notifications.saved'))
  } catch (e) {
    error.value = apiErrorMessage(e, t('auth.notifications.save_error'))
  } finally {
    saving.value = false
  }
}

onMounted(load)
</script>

<template>
  <form class="space-y-4 rounded-lg border border-neutral-200 bg-surface p-5 shadow-sm" @submit.prevent="save">
    <p v-if="loading" class="text-sm text-neutral-500" role="status">{{ t('common.loading') }}</p>
    <template v-else-if="saved !== null">
      <div class="flex items-start gap-3">
        <ToggleSwitch v-model="enabled" :disabled="saving" :label="t('auth.notifications.company_messages_email')"
          :aria-describedby="descriptionId" />
        <div>
          <p class="text-sm font-medium text-neutral-900">{{ t('auth.notifications.company_messages_email') }}</p>
          <p :id="descriptionId" class="mt-1 text-sm text-neutral-500">{{ t('auth.notifications.description') }}</p>
        </div>
      </div>
      <div class="flex flex-wrap justify-end gap-2 border-t border-neutral-100 pt-4">
        <button type="submit" :class="btnFilled('primary')" class="whitespace-nowrap" :disabled="saving || saved === enabled">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ saving ? t('common.saving') : t('common.save') }}
        </button>
      </div>
    </template>
    <p v-if="error" class="text-sm text-danger-700" role="alert">{{ error }}</p>
    <button v-if="!loading && saved === null" type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" @click="load">
      <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.uturn" /></svg>
      {{ t('common.retry') }}
    </button>
  </form>
</template>
