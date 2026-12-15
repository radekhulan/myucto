<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { btnFilled } from '@/components/ui/buttonStyles'
import { formInput as field, formLabel } from '@/components/ui/formStyles'
import { useToast } from '@/composables/useToast'
import { membershipApi, type ReminderSettings } from '@/api/nonprofitMembership'
import { errorBox, membershipError } from './membershipFormat'

/** Automatické upomínky neuhrazených předpisů (posílá je denní cron upomínek faktur). */
const props = defineProps<{ supplier: number; canManage: boolean }>()
const { t, te } = useI18n()
const toast = useToast()

const LIMITS = { days_after_due: [1, 365], interval_days: [1, 365], max_count: [1, 10] } as const
const form = reactive<ReminderSettings>({ auto_enabled: false, days_after_due: 14, interval_days: 14, max_count: 3 })
const saved = ref<ReminderSettings | null>(null)
const loading = ref(false), saving = ref(false), error = ref('')
let alive = true
onBeforeUnmount(() => { alive = false })

async function load() {
  loading.value = true; error.value = ''
  try {
    const data = await membershipApi.reminderSettings(props.supplier)
    if (!alive) return
    Object.assign(form, data); saved.value = { ...data }
  } catch (e) {
    if (alive) error.value = membershipError({ t, te }, e)
  } finally {
    if (alive) loading.value = false
  }
}
onMounted(() => { void load() })

const invalid = computed(() => (Object.keys(LIMITS) as (keyof typeof LIMITS)[])
  .some(key => !Number.isInteger(form[key]) || form[key] < LIMITS[key][0] || form[key] > LIMITS[key][1]))
const dirty = computed(() => saved.value !== null && (Object.keys(form) as (keyof ReminderSettings)[]).some(key => form[key] !== saved.value?.[key]))

async function save() {
  if (!props.canManage || saving.value || invalid.value) return
  saving.value = true; error.value = ''
  try {
    const data = await membershipApi.saveReminderSettings(props.supplier, { auto_enabled: form.auto_enabled, days_after_due: form.days_after_due, interval_days: form.interval_days, max_count: form.max_count })
    if (!alive) return
    Object.assign(form, data); saved.value = { ...data }
    toast.success(t('nonprofitMembership.reminderSettings.saved'))
  } catch (e) {
    if (alive) error.value = membershipError({ t, te }, e)
  } finally {
    if (alive) saving.value = false
  }
}
</script>

<template>
  <form class="max-w-2xl space-y-4" data-section="reminder-settings-form" @submit.prevent="save">
    <div>
      <h2 class="text-base font-semibold">{{ t('nonprofitMembership.reminderSettings.title') }}</h2>
      <p class="mt-1 text-sm text-neutral-500">{{ t('nonprofitMembership.reminderSettings.help') }}</p>
    </div>
    <p v-if="loading" role="status" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <p v-if="error" role="alert" :class="errorBox" data-section="reminder-settings-error">{{ error }}</p>
    <fieldset :disabled="!canManage || saving || loading" class="space-y-4">
      <label class="inline-flex items-center gap-2 text-sm font-medium">
        <input v-model="form.auto_enabled" type="checkbox" class="rounded border-neutral-300 text-primary-600" data-field="reminder-auto-enabled" />
        {{ t('nonprofitMembership.reminderSettings.enabled') }}
      </label>
      <div class="grid gap-3 sm:grid-cols-3">
        <label :class="formLabel">{{ t('nonprofitMembership.reminderSettings.daysAfterDue') }}
          <input v-model.number="form.days_after_due" type="number" min="1" max="365" step="1" :class="field" data-field="reminder-days-after-due" />
        </label>
        <label :class="formLabel">{{ t('nonprofitMembership.reminderSettings.intervalDays') }}
          <input v-model.number="form.interval_days" type="number" min="1" max="365" step="1" :class="field" data-field="reminder-interval-days" />
        </label>
        <label :class="formLabel">{{ t('nonprofitMembership.reminderSettings.maxCount') }}
          <input v-model.number="form.max_count" type="number" min="1" max="10" step="1" :class="field" data-field="reminder-max-count" />
        </label>
      </div>
    </fieldset>
    <p v-if="invalid" class="text-sm text-danger-600" data-field="reminder-settings-invalid">{{ t('nonprofitMembership.reminderSettings.invalid') }}</p>
    <p class="text-xs text-neutral-500">{{ t('nonprofitMembership.reminderSettings.rules') }}</p>
    <p v-if="!canManage" class="text-sm text-neutral-500" data-section="reminder-settings-readonly">{{ t('nonprofitMembership.reminderSettings.readonly') }}</p>
    <div v-if="canManage" class="flex justify-end">
      <button type="submit" :class="[btnFilled('primary'), 'whitespace-nowrap']" :disabled="saving || loading || invalid || !dirty" data-action="reminder-settings-save">
        {{ saving ? t('common.saving') : t('nonprofitMembership.reminderSettings.save') }}
      </button>
    </div>
  </form>
</template>
