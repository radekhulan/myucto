<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import CheckTable, { type CheckTableRow } from '@/components/ui/CheckTable.vue'
import StepPanel from '@/components/ui/StepPanel.vue'
import { formatDate } from '@/composables/useFormat'
import type { LegalOverview, NonprofitDppoState, NonprofitOperationKey } from '@/api/nonprofitDppoTypes'
import { NOT_ACCEPTED_CODE, type NativeResult, type NextStep } from './nonprofitDppoNextStep'
const props = defineProps<{ legal: LegalOverview; native: NonprofitDppoState | null; nativeResult: NativeResult; /** Proč se výpočet po ověření nenačetl. */ nativeReason: string; filingReady: boolean; formPeriodUnsupported: boolean; canReadReports: boolean; nextStep: NextStep; notice?: string }>()
const { t, locale } = useI18n()
const caps = computed(() => props.legal.capabilities), ready = computed(() => caps.value.calculation_ready === true)
const preliminary = computed(() => props.nativeResult === 'preliminary')
const operationKeys: NonprofitOperationKey[] = ['compute', 'finalize', 'export_xml', 'submit']
const operations = computed(() => operationKeys.flatMap(key => { const op = caps.value.operations?.[key]; return op ? [{ key, ...op, ...(preliminary.value && key !== 'compute' && op.allowed ? { allowed: false, message: t('nonprofitDppo.preliminaryBlocked') } : {}) }] : [] }))
const operationRows = computed(() => operations.value.map((op): CheckTableRow & { message: string } => {
 const row = { key: op.key, label: t(`nonprofitDppo.operations.labels.${op.key}`) }, notAccepted = op.code === NOT_ACCEPTED_CODE
 // Bez ověřeného výpočtu server ví jen to, co dovolují pravidla a akceptace; důvod stojí pod tabulkou.
 if (!ready.value && (op.allowed || notAccepted)) return { ...row, severity: 'pending', message: '' }
 return { ...row, severity: op.allowed ? 'ok' : 'warning', message: op.allowed ? '' : notAccepted ? t('nonprofitDppo.operations.notAccepted') : op.message ?? '' }
}))
/** Období mimo podporovaná pravidla: důvod nesou operace, ověření ani akceptace nic nezmění. */
const supported = computed(() => caps.value.operations?.compute?.allowed !== false)
const formManifest = computed(() => caps.value.form_manifest || null)
const addback = computed(() => props.native?.computed.nonprofit?.filing_obligation.unused_reduction_addback_kc ?? 0)
function kc(value: number) { return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(value) }
const returnLink = (tab: string) => ({ name: 'reports-income-tax', query: { type: 'po', year: String(props.legal.period.fiscal_year), tab } })
const filingActions = computed<ActionItem[]>(() => [
 { key: 'open-filing', label: t('nonprofitDppo.openFiling'), icon: 'doc', variant: 'primary', tier: props.nextStep === 'openFiling' ? 'primary' : 'secondary', show: props.filingReady, to: returnLink('nahled') },
 { key: 'open-preliminary', label: t('nonprofitDppo.openPreliminary'), icon: 'doc', variant: 'neutral', tier: 'secondary', show: preliminary.value, to: returnLink('upravy') },
 { key: 'open-calculation', label: t('nonprofitDppo.openCalculation'), icon: 'doc', variant: 'neutral', tier: 'secondary', show: props.nativeResult === 'ok' && !props.filingReady, to: returnLink('nahled') },
])
/** Proč přiznání ještě není připravené. Co nese akceptace nebo operace, tady se neopakuje. */
const reason = computed(() => {
 if (props.filingReady || !supported.value || props.formPeriodUnsupported) return ''
 if (preliminary.value) return t('nonprofitDppo.notReadyPreliminary')
 return !ready.value || props.nativeResult === 'none' ? t('nonprofitDppo.notReady') : props.nativeReason
})
</script>
<template>
 <StepPanel data-step="return" :title="t('nonprofitTaxProgress.steps.return')" :description="t('nonprofitDppo.returnHelp')" :notice="notice">
  <p v-if="native?.return.status === 'final'" class="text-sm text-success-600 dark:text-success-800" data-test="return-final">{{ t('nonprofitDppo.returnFinal') }}</p>
  <ActionBar align-start :actions="filingActions" />
  <section v-if="operations.length || formManifest" class="space-y-2" data-test="operations">
   <h3 class="font-semibold">{{ t('nonprofitDppo.operations.title') }}</h3>
   <p v-if="formManifest" class="text-sm text-neutral-500" data-test="form-manifest">{{ t('nonprofitDppo.operations.form', { code: formManifest.form_code, version: formManifest.form_version, date: formatDate(formManifest.form_date) }) }}</p>
   <CheckTable v-if="operationRows.length" :rows="operationRows"><template #value="{ row }"><span v-if="row.message" data-test="operation-message">{{ row.message }}</span></template></CheckTable>
   <div v-if="formPeriodUnsupported && formManifest" class="space-y-1 rounded-md bg-warning-50 px-3 py-2 text-sm text-warning-800" data-test="form-period-unsupported">
    <p class="font-medium">{{ t('nonprofitDppo.operations.form_period_title') }}</p>
    <p>{{ t('nonprofitDppo.operations.form_period_hint', { code: formManifest.form_code.toUpperCase(), version: formManifest.form_version, date: formatDate(formManifest.form_date) }) }}</p>
    <a :href="formManifest.official_source" target="_blank" rel="noopener noreferrer" data-test="form-period-source" class="text-xs font-medium text-primary-600 hover:underline">{{ t('nonprofitDppo.operations.form_period_link', { code: formManifest.form_code.toUpperCase() }) }} →</a>
   </div>
  </section>
  <p v-if="addback > 0" class="rounded-md bg-warning-50 px-3 py-2 text-sm text-warning-800" data-test="unused-saving">{{ t(native?.return.status === 'final' ? 'nonprofitDppo.filing.unusedSavingFinal' : 'nonprofitDppo.filing.unusedSaving', { amount: kc(addback) }) }}</p>
  <p v-if="!canReadReports" class="text-sm text-neutral-500" data-test="filing-no-right">{{ t('nonprofitDppo.filing.noRight') }}</p>
  <p v-else-if="reason" class="text-sm text-neutral-500" data-test="not-ready">{{ reason }}</p>
 </StepPanel>
</template>
