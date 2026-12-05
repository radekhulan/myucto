<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import { payrollAgreementTemplatesApi, type PayrollAgreementTemplate } from '@/api/payrollAgreementTemplates'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { formatMoneyMinor } from '@/composables/useFormat'

const props = defineProps<{
  relationType: 'dpp' | 'dpc'
  existing?: boolean
  disabled?: boolean
  canOpenCatalog?: boolean
}>()
const emit = defineEmits<{ apply: [template: PayrollAgreementTemplate] }>()
const { t } = useI18n()
const templates = ref<PayrollAgreementTemplate[]>([])
const selectedId = ref<number | ''>('')
const appliedName = ref('')
const loading = ref(true)
const error = ref('')
const options = computed(() => templates.value.filter(
  template => template.active && template.relation_type === props.relationType,
))
const selected = computed(() => options.value.find(template => template.id === selectedId.value) ?? null)

watch(() => props.relationType, () => {
  selectedId.value = ''
  appliedName.value = ''
})

onMounted(async () => {
  try {
    templates.value = await payrollAgreementTemplatesApi.list()
  } catch (exception) {
    error.value = apiErrorMessage(exception, t('payroll.agreement_templates.load_failed'))
  } finally {
    loading.value = false
  }
})

function apply() {
  if (props.disabled || selected.value === null) return
  appliedName.value = selected.value.name
  emit('apply', { ...selected.value })
}
</script>

<template>
  <div class="space-y-2 rounded-lg border border-neutral-200 bg-surface p-3" data-test="agreement-template-picker">
    <p v-if="loading" class="text-xs text-neutral-500" role="status">{{ t('common.loading') }}</p>
    <p v-else-if="error" class="text-xs text-danger-700" role="alert">{{ error }}</p>
    <template v-else>
      <div v-if="options.length" class="flex flex-wrap items-end gap-2">
        <label class="min-w-40 flex-1 text-xs font-medium text-neutral-700">
          {{ t('payroll.agreement_templates.choose') }}
          <select
            v-model="selectedId"
            :disabled="disabled"
            class="mt-1 block w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm"
            data-test="agreement-template-select"
          >
            <option value="">{{ t('payroll.agreement_templates.choose_placeholder') }}</option>
            <option v-for="template in options" :key="template.id" :value="template.id">{{ template.name }}</option>
          </select>
        </label>
        <button
          type="button"
          :class="[btnOutlineSm('primary'), 'whitespace-nowrap']"
          :disabled="selected === null || disabled"
          data-test="agreement-template-apply"
          @click="apply"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ t('payroll.agreement_templates.apply') }}
        </button>
      </div>
      <div v-else class="flex flex-wrap items-center gap-2 text-xs text-neutral-600">
        <span>{{ t('payroll.agreement_templates.no_active') }}</span>
        <RouterLink
          v-if="canOpenCatalog"
          :to="{ name: 'payroll-settings', query: { tab: 'agreement_templates' } }"
          class="font-medium text-payroll-700 underline"
        >{{ t('payroll.agreement_templates.open_catalog') }}</RouterLink>
      </div>
      <div v-if="selected" class="space-y-1 text-xs text-neutral-700" data-test="agreement-template-preview">
        <p>
          {{ selected.remuneration_type === 'hourly'
            ? t('payroll.agreement_templates.hourly_preview', { amount: formatMoneyMinor(selected.hourly_rate_minor) })
            : t('payroll.agreement_templates.monthly_preview', { amount: formatMoneyMinor(selected.monthly_gross_minor) }) }}
          <template v-if="selected.weekly_hours !== null">
            · {{ t('payroll.agreement_templates.weekly_preview', { hours: selected.weekly_hours }) }}
          </template>
        </p>
        <p v-if="selected.work_place">{{ t('payroll.agreement_templates.work_place') }} · {{ selected.work_place }}</p>
        <p v-if="selected.regular_workplace">{{ t('payroll.people.regular_workplace') }} · {{ selected.regular_workplace }}</p>
        <p class="text-neutral-500">{{ t(existing ? 'payroll.agreement_templates.version_hint' : 'payroll.agreement_templates.apply_hint') }}</p>
      </div>
      <p v-if="appliedName" class="text-xs text-payroll-700" role="status" data-test="agreement-template-applied">
        {{ t('payroll.agreement_templates.applied', { name: appliedName }) }}
      </p>
    </template>
  </div>
</template>
