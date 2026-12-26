<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import StepPanel from '@/components/ui/StepPanel.vue'
import FieldNote from '@/components/ui/FieldNote.vue'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import { formLabel, formTextarea as textarea } from '@/components/ui/formStyles'
import { formatDate, formatMoneyWhole } from '@/composables/useFormat'
import type { AcceptanceState, LegalOverview } from '@/api/nonprofitDppoTypes'
import { focusFirstInvalid, type AcceptanceForm } from './nonprofitDppoForms'
import type { NextStep } from './nonprofitDppoNextStep'
const props = defineProps<{ legal: LegalOverview; acceptance: AcceptanceState | null; acceptanceFailed: boolean; /** Proč se výpočet po ověření nenačetl. */ nativeReason: string; acceptanceHelps: boolean; formPeriodUnsupported: boolean; /** Uložené snížení podle § 20 v celých Kč; null = přiznání se nenačetlo a není známé. */ reduction: number | null; /** Otevřený formulář akceptace nebo odvolání. */ open: 'accept' | 'revoke' | null; nextStep: NextStep; locked: boolean; error?: string; notice?: string }>()
const form = defineModel<AcceptanceForm>('form', { required: true })
const emit = defineEmits<{ open: [form: 'accept' | 'revoke' | null]; change: [operation: 'accept' | 'revoke']; retry: []; reduction: [] }>()
const { t } = useI18n()
const caps = computed(() => props.legal.capabilities), ready = computed(() => caps.value.calculation_ready === true)
/** Období mimo podporovaná pravidla: důvod nesou operace, ověření ani akceptace nic nezmění. */
const supported = computed(() => caps.value.operations?.compute?.allowed !== false)
/** Proč teď akceptovat nejde; platí první důvod. Odvolání na něm nezávisí. */
const acceptBlock = computed(() => props.acceptance?.accepted || !supported.value ? null : props.formPeriodUnsupported ? 'uselessNow' : !props.acceptanceHelps ? null : !ready.value ? 'notReady' : !props.acceptance?.can_change ? 'adminOnly' : null)
/** Akceptace by teď nic neodemkla; krok to musí říct sám, tlačítko nemá. */
const uselessReason = computed(() => props.open || props.acceptance?.accepted || acceptBlock.value || props.acceptanceHelps ? ''
 : (supported.value ? props.nativeReason : caps.value.operations?.compute?.message) || t('nonprofitDppo.acceptance.blockedElsewhere'))
const acceptanceActions = computed<ActionItem[]>(() => {
 const a = props.acceptance
 if (!a) return []
 return [
  { key: 'open-acceptance', label: t('nonprofitDppo.acceptance.accept'), icon: 'check', variant: 'success', tier: props.nextStep === 'accept' ? 'primary' : 'secondary', show: !a.accepted && a.can_change && props.acceptanceHelps && !props.open, disabled: props.locked || !ready.value, disabledReason: ready.value ? undefined : t('nonprofitDppo.acceptance.notReady'), expanded: false, run: () => emit('open', 'accept') },
  { key: 'open-revoke', label: t('nonprofitDppo.acceptance.revoke'), icon: 'uturn', variant: 'warning', tier: 'secondary', show: a.accepted && a.can_change && !props.open, disabled: props.locked, expanded: false, run: () => emit('open', 'revoke') },
 ]
})
/** Pokus odeslat neúplný formulář; další úprava výzvu zruší. */
const incomplete = ref(false), formRoot = ref<HTMLElement | null>(null)
watch([form, () => props.open], () => { incomplete.value = false }, { deep: true, flush: 'sync' })
const missing = (value: string) => incomplete.value && !value.trim()
function submit(operation: 'accept' | 'revoke') {
 const f = form.value
 incomplete.value = !f.confirmed || !f.reason.trim() || (operation === 'accept' && !f.reference.trim())
 if (incomplete.value) void focusFirstInvalid(formRoot.value)
 else emit('change', operation)
}
const formActions = computed<ActionItem[]>(() => [
 { key: 'accept-calculation', label: t('nonprofitDppo.acceptance.accept'), icon: 'check', variant: 'success', tier: props.nextStep === 'acceptForm' ? 'primary' : 'secondary', show: props.open === 'accept', disabled: props.locked || !ready.value || Boolean(props.nativeReason), disabledReason: !ready.value ? t('nonprofitDppo.acceptance.notReady') : props.nativeReason || undefined, run: () => submit('accept') },
 { key: 'revoke-calculation', label: t('nonprofitDppo.acceptance.revoke'), icon: 'uturn', variant: 'warning', tier: props.nextStep === 'revokeForm' ? 'primary' : 'secondary', show: props.open === 'revoke', disabled: props.locked, run: () => submit('revoke') },
 { key: 'cancel-acceptance', label: t('common.cancel'), icon: 'x', variant: 'neutral', tier: 'secondary', disabled: props.locked, run: () => emit('open', null) },
])
const retry = computed<ActionItem[]>(() => [{ key: 'retry-acceptance', label: t('nonprofitDppo.savingsRetry'), icon: 'cycle', variant: 'neutral', tier: 'secondary', disabled: props.locked, run: () => emit('retry') }])
const reductionAction = computed<ActionItem[]>(() => [{ key: 'to-reduction', label: t(props.reduction ? 'nonprofitDppo.changeReduction' : 'nonprofitDppo.toReduction'), icon: 'edit', variant: 'neutral', tier: 'secondary', disabled: props.locked, run: () => emit('reduction') }])
</script>
<template>
 <StepPanel data-step="acceptance" :title="t('nonprofitTaxProgress.steps.acceptance')" :description="t('nonprofitDppo.acceptance.help')" :error="error" :notice="notice">
  <div v-if="acceptanceFailed" class="space-y-2" data-test="acceptance-failed"><p role="alert" class="text-sm text-danger-700">{{ t('nonprofitDppo.acceptance.loadFailed') }}</p><ActionBar align-start :actions="retry" /></div>
  <section v-if="acceptance" class="space-y-3" data-test="acceptance">
   <p data-test="acceptance-state" class="flex flex-wrap items-center gap-2"><StatusBadge :tone="acceptance.accepted ? 'success' : 'warning'">{{ t(acceptance.accepted ? 'nonprofitDppo.acceptance.accepted' : acceptance.stale ? 'nonprofitDppo.acceptance.stale' : 'nonprofitDppo.acceptance.notAccepted') }}</StatusBadge> <span class="text-sm text-neutral-500">{{ t('nonprofitDppo.acceptance.binding', { ruleset: acceptance.binding.ruleset, version: acceptance.binding.form_version }) }}</span></p>
   <p v-if="acceptance.head" class="break-words text-sm">{{ t('nonprofitDppo.acceptance.last', { date: formatDate(acceptance.head.created_at) }) }} · {{ acceptance.head.verification_reference || acceptance.head.reason }}</p>
   <p v-if="acceptBlock && !(acceptBlock === 'notReady' && acceptance.can_change)" class="text-sm text-neutral-500" data-test="acceptance-block">{{ t(`nonprofitDppo.acceptance.${acceptBlock}`) }}</p>
   <p v-if="uselessReason" class="text-sm text-neutral-500" data-test="acceptance-useless">{{ uselessReason }}</p>
   <div v-if="reduction !== null && (nextStep === 'accept' || nextStep === 'acceptForm')" class="flex flex-wrap items-center gap-3 text-sm text-neutral-500" data-test="reduction-before-acceptance"><span>{{ reduction > 0 ? t('nonprofitDppo.reductionState.inAcceptance', { amount: formatMoneyWhole(reduction) }) : t('nonprofitDppo.reductionState.beforeAcceptance') }}</span><ActionBar align-start :actions="reductionAction" /></div>
   <ActionBar align-start v-if="!open" :actions="acceptanceActions" />
   <div v-else ref="formRoot" class="space-y-3" data-test="acceptance-form">
    <fieldset :disabled="locked" class="min-w-0 space-y-3">
     <label v-if="open === 'accept'" :class="formLabel"><span>{{ t('nonprofitDppo.acceptance.reference') }}<RequiredMark /></span><textarea v-model="form.reference" data-field="acceptance-reference" maxlength="500" :aria-invalid="missing(form.reference) || undefined" :class="textarea" /><span class="text-xs text-neutral-500">{{ t('nonprofitDppo.acceptance.referenceExample') }}</span><FieldNote :error="missing(form.reference) ? t('nonprofitTaxJ6.fieldRequired') : null" /></label>
     <label :class="formLabel"><span>{{ t(open === 'revoke' ? 'nonprofitDppo.acceptance.revokeReason' : 'nonprofitDppo.reason') }}<RequiredMark /></span><textarea v-model="form.reason" data-field="acceptance-reason" maxlength="2000" :aria-invalid="missing(form.reason) || undefined" :class="textarea" /><FieldNote :error="missing(form.reason) ? t('nonprofitTaxJ6.fieldRequired') : null" /></label>
     <label class="flex items-start gap-2 text-sm"><input v-model="form.confirmed" data-field="acceptance-confirmed" type="checkbox" class="mt-1" :aria-invalid="incomplete && !form.confirmed || undefined" /><span>{{ t(open === 'revoke' ? 'nonprofitDppo.acceptance.revokeConfirm' : 'nonprofitDppo.acceptance.confirm') }}<RequiredMark /></span></label>
    </fieldset>
    <p v-if="incomplete" role="status" class="text-sm text-warning-700" data-test="acceptance-incomplete">{{ t(open === 'revoke' ? 'nonprofitDppo.acceptance.revokeIncomplete' : 'nonprofitDppo.acceptance.incomplete') }}</p>
    <ActionBar align-start :actions="formActions" />
   </div>
  </section>
 </StepPanel>
</template>
