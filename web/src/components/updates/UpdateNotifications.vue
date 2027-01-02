<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { updateApi, type UpdateMailResult, type UpdateSettings, type UpdateSettingsInput } from '@/api/update'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formBox, formControl, formLabel, formTextarea } from '@/components/ui/formStyles'
import ToggleSwitch from '@/components/ui/ToggleSwitch.vue'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import { apiErrorMessage } from '@/api/errors'
import { splitRecipients } from '@/components/updates/recipients'

const EVENTS = ['notify_available', 'notify_manual_success', 'notify_auto_success', 'notify_failed'] as const
const { t, d } = useI18n()
const toast = useToast()
const auth = useAuthStore()
const settings = ref<UpdateSettings | null>(null)
const form = ref<Omit<UpdateSettingsInput, 'recipients'> | null>(null)
const recipients = ref('')
const error = ref('')
const saving = ref(false)
const testing = ref(false)

// Ve spravované instalaci verze nasazuje provozovatel: dostupnou verzi ani automatiku tam nelze použít.
const events = computed(() => EVENTS.filter(e => !settings.value?.managed || (e !== 'notify_available' && e !== 'notify_auto_success')))
const anyActive = computed(() => !!form.value && (form.value.auto_enabled || EVENTS.some(e => form.value![e])))

function apply(data: UpdateSettings) {
  settings.value = data
  form.value = {
    notify_available: data.notify_available, notify_manual_success: data.notify_manual_success,
    notify_auto_success: data.notify_auto_success, notify_failed: data.notify_failed,
    locale: data.locale, auto_enabled: data.auto_enabled, auto_time: data.auto_time,
  }
  recipients.value = data.recipients.join('\n')
}

async function load() {
  error.value = ''
  try {
    const data = await updateApi.settings()
    apply(data)
    if (!data.recipients.length) recipients.value = auth.user?.email ?? ''
  } catch (e) {
    error.value = apiErrorMessage(e, t('updates.settings_load_failed'))
  }
}
onMounted(load)

async function save() {
  if (!form.value || saving.value) return
  saving.value = true
  try {
    apply(await updateApi.saveSettings({ ...form.value, recipients: splitRecipients(recipients.value) }))
    toast.success(t('common.saved'))
  } catch (e) {
    toast.error(apiErrorMessage(e, t('updates.settings_save_failed')))
  } finally {
    saving.value = false
  }
}

function report(result: UpdateMailResult) {
  if (result.sent.length) toast.success(t('updates.mail_sent', { recipients: result.sent.join(', ') }))
  for (const f of result.failed) toast.error(t('updates.mail_failed', { recipient: f.recipient, error: f.error }))
}

async function test() {
  if (!form.value || testing.value) return
  testing.value = true
  try {
    report(await updateApi.testSettings(splitRecipients(recipients.value), form.value.locale))
  } catch (e) {
    toast.error(apiErrorMessage(e, t('updates.mail_send_failed')))
  } finally {
    testing.value = false
  }
}
</script>

<template>
  <div>
    <div v-if="error" class="rounded-md border border-danger-500/40 bg-danger-50 p-4 text-sm text-danger-600">
      {{ error }}
      <button type="button" class="ml-2 cursor-pointer underline" @click="load">{{ t('common.retry') }}</button>
    </div>
    <p v-else-if="!form || !settings" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <form v-else class="space-y-5" @submit.prevent="save">
      <div v-if="anyActive && !settings.task_running" class="rounded-md border border-warning-200 bg-warning-50 p-3 text-sm text-warning-900" data-testid="update-task-missing">
        <p class="font-medium">{{ t('updates.task_missing_title') }}</p>
        <p class="mt-1">{{ t('updates.task_missing_text') }}</p>
        <p class="mt-2 flex flex-wrap gap-3 text-xs">
          <RouterLink to="/admin/cron-jobs" class="text-primary-600 hover:underline">{{ t('updates.task_missing_link') }} →</RouterLink>
          <a href="/manual?ch=102_Aktualizace" target="_blank" rel="noopener" class="text-primary-600 hover:underline">{{ t('updates.watcher_manual_link') }} →</a>
        </p>
      </div>

      <section :class="formBox">
        <h2 class="text-lg font-semibold text-neutral-900">{{ t('updates.notify_title') }}</h2>
        <p class="text-sm text-neutral-500">{{ t('updates.notify_hint') }}</p>
        <div v-for="event in events" :key="event" class="flex items-start gap-3">
          <ToggleSwitch v-model="form[event]" :label="t(`updates.${event}`)" class="mt-0.5" :data-test="event" />
          <div class="text-sm"><div class="font-medium text-neutral-900">{{ t(`updates.${event}`) }}</div><div class="text-neutral-500">{{ t(`updates.${event}_hint`) }}</div></div>
        </div>
        <label :class="formLabel">{{ t('updates.recipients') }}
          <textarea v-model="recipients" rows="3" :class="formTextarea" data-test="recipients"></textarea>
          <span class="text-xs text-neutral-500">{{ t('updates.recipients_hint') }}</span>
        </label>
        <label :class="formLabel">{{ t('updates.mail_locale') }}
          <select v-model="form.locale" :class="[formControl, 'w-40']">
            <option value="cs">Čeština</option>
            <option value="en">English</option>
          </select>
        </label>
        <button type="button" :class="btnOutline('neutral')" :disabled="testing || !recipients.trim()" data-test="send-test" @click="test">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.send" /></svg>
          {{ t('updates.send_test') }}
        </button>
      </section>

      <section v-if="!settings.managed" :class="formBox" data-testid="auto-update">
        <h2 class="text-lg font-semibold text-neutral-900">{{ t('updates.auto_title') }}</h2>
        <p class="text-sm text-neutral-500">{{ t('updates.auto_hint') }}</p>
        <p v-if="settings.auto_unavailable === 'not_docker'" class="rounded-md bg-neutral-50 p-3 text-sm text-neutral-700">{{ t('updates.auto_not_docker') }}</p>
        <template v-else>
          <p v-if="settings.auto_unavailable === 'watcher_missing'" class="rounded-md border border-warning-200 bg-warning-50 p-3 text-sm text-warning-900">{{ t('updates.auto_watcher_missing') }}</p>
          <div class="flex flex-wrap items-center gap-3 text-sm">
            <ToggleSwitch v-model="form.auto_enabled" :label="t('updates.auto_enabled')" data-test="auto-enabled" />
            <span class="font-medium text-neutral-900">{{ t('updates.auto_enabled') }}</span>
            <label class="inline-flex items-center gap-2">{{ t('updates.auto_time') }}
              <input v-model="form.auto_time" type="time" required :class="formControl" :disabled="!form.auto_enabled" />
            </label>
            <span class="text-neutral-500">{{ settings.timezone }}</span>
          </div>
          <p v-if="settings.auto_last_at && settings.auto_last_result" class="text-sm text-neutral-600">
            {{ t('updates.auto_last', { time: d(new Date(settings.auto_last_at), { dateStyle: 'medium', timeStyle: 'short' }) }) }}
            {{ t(`updates.auto_result_${settings.auto_last_result}`) }}
            <span v-if="settings.auto_last_message" class="block break-words text-neutral-500">{{ settings.auto_last_message }}</span>
          </p>
        </template>
      </section>

      <button type="submit" :class="btnFilled('primary')" :disabled="saving" data-test="save">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
        {{ t('common.save') }}
      </button>
    </form>
  </div>
</template>
