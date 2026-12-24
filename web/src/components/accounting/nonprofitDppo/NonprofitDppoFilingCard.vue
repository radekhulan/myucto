<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import { formLabel, formTextarea as textarea } from '@/components/ui/formStyles'
import { formatDate } from '@/composables/useFormat'
import type { AcceptanceState, LegalOverview, NonprofitDppoState, NonprofitOperationKey } from '@/api/nonprofitDppoTypes'
import NonprofitDppoCard from './NonprofitDppoCard.vue'
import type { AcceptanceForm } from './nonprofitDppoForms'
import { NOT_ACCEPTED_CODE, type NativeResult, type NextStep } from './nonprofitDppoNextStep'
const props = defineProps<{ legal: LegalOverview; acceptance: AcceptanceState | null; acceptanceFailed: boolean; native: NonprofitDppoState | null; nativeResult: NativeResult; /** Proč se výpočet po ověření nenačetl. */ nativeReason: string; filingReady: boolean; formPeriodUnsupported: boolean; canReadReports: boolean; /** Otevřený formulář akceptace nebo odvolání. */ open: 'accept' | 'revoke' | null; nextStep: NextStep; locked: boolean; error?: string }>()
const form = defineModel<AcceptanceForm>('form', { required: true })
const emit = defineEmits<{ open: [form: 'accept' | 'revoke' | null]; change: [operation: 'accept' | 'revoke']; retry: [] }>()
const { t, locale } = useI18n()
const caps = computed(() => props.legal.capabilities), ready = computed(() => caps.value.calculation_ready === true)
const preliminary = computed(() => props.nativeResult === 'preliminary')
const operationKeys: NonprofitOperationKey[] = ['compute', 'finalize', 'export_xml', 'submit']
const operations = computed(() => operationKeys.flatMap(key => { const op = caps.value.operations?.[key]; return op ? [{ key, ...op, ...(preliminary.value && key !== 'compute' && op.allowed ? { allowed: false, message: t('nonprofitDppo.preliminaryBlocked') } : {}) }] : [] }))
/** Období mimo podporovaná pravidla: důvod nesou operace, ověření ani akceptace nic nezmění. */
const supported = computed(() => caps.value.operations?.compute?.allowed !== false)
const formManifest = computed(() => caps.value.form_manifest || null)
const addback = computed(() => props.native?.computed.nonprofit?.filing_obligation.unused_reduction_addback_kc ?? 0)
function kc(value: number) { return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(value) }
/** Akceptace má smysl, jen když přiznání neblokuje jiný důvod než ona sama; ten jiný nese karta nebo operace. */
const acceptanceHelps = computed(() => {
 const finalize = caps.value.operations?.finalize
 return supported.value && !props.formPeriodUnsupported && !props.nativeReason && (!finalize || finalize.allowed || finalize.code === NOT_ACCEPTED_CODE)
})
/** Proč teď akceptovat nejde; platí první důvod. Odvolání na něm nezávisí. */
const acceptBlock = computed(() => props.acceptance?.accepted || !supported.value ? null : props.formPeriodUnsupported ? 'uselessNow' : !acceptanceHelps.value ? null : !ready.value ? 'notReady' : !props.acceptance?.can_change ? 'adminOnly' : null)
const acceptanceActions = computed<ActionItem[]>(() => {
 const a = props.acceptance
 if (!a) return []
 return [
  { key: 'open-acceptance', label: t('nonprofitDppo.acceptance.accept'), icon: 'check', variant: 'success', tier: 'secondary', show: !a.accepted && a.can_change && acceptanceHelps.value && !props.open && props.nextStep !== 'accept', disabled: props.locked || !ready.value, disabledReason: ready.value ? undefined : t('nonprofitDppo.acceptance.notReady'), expanded: false, run: () => emit('open', 'accept') },
  { key: 'open-revoke', label: t('nonprofitDppo.acceptance.revoke'), icon: 'uturn', variant: 'warning', tier: 'secondary', show: a.accepted && a.can_change && !props.open, disabled: props.locked, expanded: false, run: () => emit('open', 'revoke') },
 ]
})
const formActions = computed<ActionItem[]>(() => [
 { key: 'accept-calculation', label: t('nonprofitDppo.acceptance.accept'), icon: 'check', variant: 'success', tier: props.nextStep === 'acceptForm' ? 'primary' : 'secondary', show: props.open === 'accept', disabled: props.locked || !ready.value || Boolean(props.nativeReason) || !form.value.confirmed || !form.value.reference.trim() || !form.value.reason.trim(), disabledReason: !ready.value ? t('nonprofitDppo.acceptance.notReady') : props.nativeReason || undefined, run: () => emit('change', 'accept') },
 { key: 'revoke-calculation', label: t('nonprofitDppo.acceptance.revoke'), icon: 'uturn', variant: 'warning', tier: props.nextStep === 'revokeForm' ? 'primary' : 'secondary', show: props.open === 'revoke', disabled: props.locked || !form.value.confirmed || !form.value.reason.trim(), run: () => emit('change', 'revoke') },
 { key: 'cancel-acceptance', label: t('common.cancel'), icon: 'x', variant: 'neutral', tier: 'secondary', disabled: props.locked, run: () => emit('open', null) },
])
const retry = computed<ActionItem[]>(() => [{ key: 'retry-acceptance', label: t('nonprofitDppo.savingsRetry'), icon: 'cycle', variant: 'neutral', tier: 'secondary', disabled: props.locked, run: () => emit('retry') }])
const returnLink = (tab: string) => ({ name: 'reports-income-tax', query: { type: 'po', year: String(props.legal.period.fiscal_year), tab } })
const filingActions = computed<ActionItem[]>(() => [
 { key: 'open-filing', label: t('nonprofitDppo.openFiling'), icon: 'doc', variant: 'primary', tier: 'secondary', show: props.filingReady && props.nextStep !== 'openFiling', to: returnLink('nahled') },
 { key: 'open-preliminary', label: t('nonprofitDppo.openPreliminary'), icon: 'doc', variant: 'neutral', tier: 'secondary', show: preliminary.value, to: returnLink('upravy') },
 { key: 'open-calculation', label: t('nonprofitDppo.openCalculation'), icon: 'doc', variant: 'neutral', tier: 'secondary', show: props.nativeResult === 'ok' && !props.filingReady, to: returnLink('nahled') },
])
type CardState = { state: 'done' | 'attention' | 'idle'; label: string; note: string }
/** Popisek a vysvětlení karty drží pohromadě: bez vysvětlení smí zůstat jen stav, jehož důvod nese akceptace nebo operace. */
const state = computed<CardState>(() => {
 const idle = (note = '', label = 'waiting'): CardState => ({ state: 'idle', label, note })
 if (props.filingReady) return { state: 'done', label: 'ready', note: '' }
 if (!supported.value || props.formPeriodUnsupported) return idle()
 if (!ready.value) return idle(t('nonprofitDppo.notReady'))
 if (preliminary.value) return { state: 'attention', label: 'preliminary', note: t('nonprofitDppo.notReadyPreliminary') }
 if (props.nativeResult === 'none') return idle(t('nonprofitDppo.notReady'))
 if (props.nativeReason) return idle(props.nativeReason)
 if (props.acceptance && !props.acceptance.accepted && acceptanceHelps.value) return { state: 'attention', label: 'acceptance', note: '' }
 return idle('', props.canReadReports ? 'waiting' : '')
})
</script>
<template>
 <NonprofitDppoCard step="filing" :number="4" :title="t('nonprofitDppo.filing.title')" :state="state.state" :state-label="state.label ? t(`nonprofitDppo.filing.state.${state.label}`) : ''" :error="error">
  <div v-if="acceptanceFailed" class="space-y-2" data-test="acceptance-failed"><p role="alert" class="text-sm text-danger-700">{{ t('nonprofitDppo.acceptance.loadFailed') }}</p><ActionBar :actions="retry" /></div>
  <section v-if="acceptance" class="space-y-3" data-test="acceptance">
   <h3 class="font-semibold">{{ t('nonprofitDppo.acceptance.title') }}</h3>
   <p class="text-sm text-neutral-500">{{ t('nonprofitDppo.acceptance.help') }}</p>
   <p data-test="acceptance-state" class="flex flex-wrap items-center gap-2"><span :class="acceptance.accepted ? 'rounded-full bg-success-50 px-2 py-0.5 text-sm text-success-700 dark:text-success-800' : 'rounded-full bg-warning-50 px-2 py-0.5 text-sm text-warning-800'">{{ t(acceptance.accepted ? 'nonprofitDppo.acceptance.accepted' : acceptance.stale ? 'nonprofitDppo.acceptance.stale' : 'nonprofitDppo.acceptance.notAccepted') }}</span> <span class="text-sm text-neutral-500">{{ t('nonprofitDppo.acceptance.binding', { ruleset: acceptance.binding.ruleset, version: acceptance.binding.form_version }) }}</span></p>
   <p v-if="acceptance.head" class="break-words text-sm">{{ t('nonprofitDppo.acceptance.last', { date: formatDate(acceptance.head.created_at) }) }} · {{ acceptance.head.verification_reference || acceptance.head.reason }}</p>
   <p v-if="acceptBlock && !(acceptBlock === 'notReady' && acceptance.can_change)" class="text-sm text-neutral-500" data-test="acceptance-block">{{ t(`nonprofitDppo.acceptance.${acceptBlock}`) }}</p>
   <ActionBar v-if="!open" :actions="acceptanceActions" />
   <div v-else class="space-y-3" data-test="acceptance-form">
    <fieldset :disabled="locked" class="min-w-0 space-y-3">
     <label v-if="open === 'accept'" :class="formLabel">{{ t('nonprofitDppo.acceptance.reference') }}<textarea v-model="form.reference" data-field="acceptance-reference" maxlength="500" :class="textarea" /></label>
     <label :class="formLabel">{{ t('nonprofitDppo.reason') }}<textarea v-model="form.reason" data-field="acceptance-reason" maxlength="2000" :class="textarea" /></label>
     <label class="flex items-start gap-2 text-sm"><input v-model="form.confirmed" data-field="acceptance-confirmed" type="checkbox" class="mt-1" />{{ t(open === 'revoke' ? 'nonprofitDppo.acceptance.revokeConfirm' : 'nonprofitDppo.acceptance.confirm') }}</label>
    </fieldset>
    <ActionBar :actions="formActions" />
   </div>
  </section>
  <section v-if="operations.length || formManifest" class="space-y-2" data-test="operations">
   <h3 class="font-semibold">{{ t('nonprofitDppo.operations.title') }}</h3>
   <p v-if="formManifest" class="text-sm text-neutral-500" data-test="form-manifest">{{ t('nonprofitDppo.operations.form', { code: formManifest.form_code, version: formManifest.form_version, date: formatDate(formManifest.form_date) }) }}</p>
   <ul v-if="operations.length" class="space-y-1 text-sm">
    <li v-for="op in operations" :key="op.key" :data-operation="op.key" :data-allowed="String(op.allowed)"><span class="font-medium">{{ t(`nonprofitDppo.operations.labels.${op.key}`) }}</span> · <span :class="op.allowed ? 'text-success-700 dark:text-success-800' : 'text-warning-700'">{{ t(op.allowed ? 'nonprofitDppo.operations.supported' : 'nonprofitDppo.operations.blocked') }}</span><span v-if="!op.allowed && op.message" data-test="operation-message"> - {{ op.message }}</span></li>
   </ul>
   <div v-if="formPeriodUnsupported && formManifest" class="space-y-1 rounded-md bg-warning-50 px-3 py-2 text-sm text-warning-800" data-test="form-period-unsupported">
    <p class="font-medium">{{ t('nonprofitDppo.operations.form_period_title') }}</p>
    <p>{{ t('nonprofitDppo.operations.form_period_hint', { code: formManifest.form_code.toUpperCase(), version: formManifest.form_version, date: formatDate(formManifest.form_date) }) }}</p>
    <a :href="formManifest.official_source" target="_blank" rel="noopener noreferrer" data-test="form-period-source" class="text-xs font-medium text-primary-600 hover:underline">{{ t('nonprofitDppo.operations.form_period_link', { code: formManifest.form_code.toUpperCase() }) }} →</a>
   </div>
  </section>
  <p v-if="addback > 0" class="rounded-md bg-warning-50 px-3 py-2 text-sm text-warning-800" data-test="unused-saving">{{ t(native?.return.status === 'final' ? 'nonprofitDppo.filing.unusedSavingFinal' : 'nonprofitDppo.filing.unusedSaving', { amount: kc(addback) }) }}</p>
  <p v-if="!canReadReports" class="text-sm text-neutral-500" data-test="filing-no-right">{{ t('nonprofitDppo.filing.noRight') }}</p>
  <p v-else-if="state.note" class="text-sm text-neutral-500" data-test="not-ready">{{ state.note }}</p>
  <ActionBar :actions="filingActions" />
 </NonprofitDppoCard>
</template>
