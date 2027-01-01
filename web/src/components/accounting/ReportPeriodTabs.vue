<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { accountingApi, type AccountingPeriod } from '@/api/accounting'
import { apiErrorMessage } from '@/api/errors'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import { appIsoDate } from '@/utils/date'
import { missingRunningPeriod, periodOptionLabel } from '@/utils/accountingPeriod'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'

/** Záložky posledních účetních období nad sestavou. Chybí-li období pro dnešek, nabídne jeho založení. */
const props = defineProps<{ periods: readonly AccountingPeriod[]; periodId: number | '' }>()
const emit = defineEmits<{ switch: [periodId: number]; created: [period: AccountingPeriod] }>()
const { t } = useI18n()
const auth = useAuthStore()
const toast = useToast()

/** Starší období zůstávají ve filtru Období. */
const MAX_TABS = 4
const tabs = computed(() => [...props.periods]
  .sort((a, b) => b.starts_on.localeCompare(a.starts_on))
  .filter((period, index) => index < MAX_TABS || period.id === props.periodId))
const missing = computed(() => auth.canWrite('accounting') ? missingRunningPeriod(props.periods, appIsoDate()) : undefined)

const creating = ref(false)
async function create() {
  if (!missing.value || creating.value) return
  creating.value = true
  try {
    const period = await accountingApi.createPeriod(missing.value)
    emit('created', period)
    emit('switch', period.id)
  } catch (error) {
    toast.error(apiErrorMessage(error))
  } finally {
    creating.value = false
  }
}
</script>

<template>
  <div v-if="tabs.length > 1 || missing" class="mb-4 flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-neutral-200">
    <div role="tablist" class="-mb-px flex min-w-0 gap-1 overflow-x-auto" :aria-label="t('accounting.period_tabs.label')" data-test="report-periods">
      <button v-for="period in tabs" :key="period.id" type="button" role="tab" :aria-selected="period.id === periodId" :data-test="`report-period-${period.fiscal_year}`"
        class="cursor-pointer whitespace-nowrap border-b-2 px-3 py-2 text-sm transition"
        :class="period.id === periodId ? 'border-primary-600 font-medium text-primary-700' : 'border-transparent text-neutral-600 hover:text-neutral-900'"
        @click="period.id !== periodId && emit('switch', period.id)">{{ periodOptionLabel(period) }}</button>
    </div>
    <button v-if="missing" type="button" :disabled="creating" :class="[btnOutlineSm('primary'), 'my-1 whitespace-nowrap']"
      :title="t('accounting.period_tabs.create_hint')" data-test="report-period-create" @click="create">
      <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
      {{ t('accounting.period_tabs.create', { year: periodOptionLabel(missing) }) }}
    </button>
  </div>
</template>
