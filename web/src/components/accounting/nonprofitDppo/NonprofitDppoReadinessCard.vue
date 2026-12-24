<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import type { LegalOverview, ReadinessStep } from '@/api/nonprofitDppoTypes'
import { PENDING_RESULT_CODE, resultDecisionLink } from '@/utils/resultDecisionLink'
import NonprofitDppoCard from './NonprofitDppoCard.vue'
import { SOURCES_INCOMPLETE_CODE } from './nonprofitDppoNextStep'
import { periodLocked } from './nonprofitDppoPeriod'
const props = defineProps<{ legal: LegalOverview; supported: boolean; canManage: boolean; canWriteAccounting: boolean; /** Ověření už stojí v horní liště. */ checkInBar: boolean; locked: boolean; loading: boolean; /** Počet řádků se zjištěním; null = nezjištěn. */ findingCount: number | null; /** Použití úspory změnilo základ daně. */ recheck: boolean; error?: string }>()
const emit = defineEmits<{ check: []; profile: [] }>()
const { t } = useI18n()
const caps = computed(() => props.legal.capabilities)
const closed = computed(() => periodLocked(props.legal.period)), approved = computed(() => String(props.legal.period.status) === 'approved')
const checked = computed(() => caps.value.readiness_checked === true)
// Kroky ukazujeme jen po kontrole; obecná chyba (období, rámec) nevyhodnotí žádný krok a její důvod stojí sám v seznamu pod nimi.
const steps = computed(() => {
 const all = checked.value ? caps.value.readiness_steps ?? [] : []
 return all.some(step => step.status !== 'not_evaluated') ? all : []
})
const otherFindings = computed(() => {
 const shown = new Set(steps.value.filter(step => step.status === 'failed').map(step => step.code))
 // Důvod nepodporovaného období stojí už v úvodu karty.
 const intro = props.supported ? null : caps.value.operations?.compute?.message
 return caps.value.preparation_findings.filter(finding => !shown.has(finding.code) && finding.message !== intro)
})
const blocked = computed(() => steps.value.some(step => step.status === 'failed'))
const isAssessment = (step: ReadinessStep) => step.step === 'sources' || step.step === 'profile_match'
const assessmentFailed = computed(() => steps.value.some(step => step.status === 'failed' && isAssessment(step)))
const needsConfirmation = computed(() => steps.value.some(step => step.status === 'failed' && isAssessment(step) && step.code !== SOURCES_INCOMPLETE_CODE))
const assessment = computed(() => ({ name: 'accounting-nonprofit-tax', params: { id: String(props.legal.period.id) } }))
const closing = computed(() => ({ name: 'accounting-period-closing', params: { id: String(props.legal.period.id) } }))
/** Odkaz určuje krok, kód ho jen zpřesní. V uzavřeném období podklady ani posouzení opravit nejde, místo odkazu stojí vysvětlení. */
function link(step: ReadinessStep): { to: RouteLocationRaw; label: string } | null {
 if (step.step === 'return_data') return step.code === PENDING_RESULT_CODE && props.canManage ? { to: resultDecisionLink(props.legal.period.id), label: t('nonprofitDppo.readiness.links.return_data') } : null
 if (!isAssessment(step) || closed.value) return null
 if (step.code === SOURCES_INCOMPLETE_CODE) return { to: { ...assessment.value, query: { findings: '1', ...(props.canWriteAccounting ? { bulk: '1' } : {}) } }, label: t(props.canWriteAccounting ? 'nonprofitDppo.readiness.links.complete' : 'nonprofitDppo.readiness.links.show_lines') }
 return { to: step.step === 'sources' ? { ...assessment.value, query: { findings: '1' } } : assessment.value, label: t('nonprofitDppo.readiness.links.sources') }
}
const state = computed(() => !checked.value ? { state: 'idle' as const, label: 'not_evaluated' } : caps.value.calculation_ready ? { state: 'done' as const, label: 'ok' } : { state: 'attention' as const, label: 'failed' })
const actions = computed<ActionItem[]>(() => [{ key: 'check-readiness', label: t(checked.value ? 'nonprofitDppo.checkAgain' : 'nonprofitDppo.checkReadiness'), icon: 'search', variant: 'neutral', tier: 'secondary', show: !props.checkInBar, disabled: props.locked, loading: props.loading, run: () => emit('check') }])
</script>
<template>
 <NonprofitDppoCard step="readiness" :error="error" :number="2" :title="t('nonprofitDppo.readiness.title')" :state="state.state" :state-label="t(`nonprofitDppo.readiness.status.${state.label}`)">
  <p v-if="!supported" class="text-sm text-warning-700" data-test="period-unsupported">{{ caps.operations?.compute?.message }}</p>
  <p v-else-if="recheck && !checked" role="status" class="text-sm text-warning-700" data-test="readiness-recheck">{{ t('nonprofitDppo.readiness.recheckSavings') }}</p>
  <p v-else-if="caps.readiness_checked === false && caps.native_dppo" class="text-sm text-neutral-500" data-test="readiness-pending">{{ t('nonprofitDppo.readinessPending') }}</p>
  <div role="status" class="space-y-3">
   <ul v-if="steps.length" class="space-y-3 text-sm" data-test="readiness-steps">
    <li v-for="step in steps" :key="step.step" :data-step="step.step" :data-status="step.status" class="space-y-1">
     <p><span class="font-medium">{{ t(`nonprofitDppo.readiness.steps.${step.step}`) }}</span> · <span :class="step.status === 'ok' ? 'text-success-700 dark:text-success-800' : step.status === 'failed' ? 'text-warning-700' : 'text-neutral-500'">{{ t(`nonprofitDppo.readiness.status.${step.status}`) }}</span></p>
     <p v-if="step.status === 'failed' && isAssessment(step) && findingCount" class="font-medium" data-test="finding-count">{{ t('nonprofitDppo.readiness.findingCount', { n: findingCount }, findingCount) }}</p>
     <p v-if="step.message">{{ step.message }}</p>
     <p v-if="step.step === 'profile_match' && step.pinned_profile_revision != null && step.current_profile_revision != null && step.pinned_profile_revision !== step.current_profile_revision" data-test="readiness-profile-revisions" class="text-neutral-600">{{ t('nonprofitDppo.readiness.profileRevisions', { pinned: step.pinned_profile_revision, current: step.current_profile_revision }) }}</p>
     <RouterLink v-if="step.status === 'failed' && link(step)" :to="link(step)!.to" data-test="readiness-link" :class="[btnOutline('primary'), 'whitespace-nowrap']"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.edit" /></svg>{{ link(step)!.label }}</RouterLink>
     <button v-else-if="step.status === 'failed' && step.step === 'legal_profile'" type="button" data-test="readiness-profile" :class="[btnOutline('primary'), 'whitespace-nowrap']" @click="emit('profile')"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.edit" /></svg>{{ t('nonprofitDppo.readiness.links.legal_profile') }}</button>
    </li>
   </ul>
   <ul v-if="otherFindings.length" class="list-disc space-y-1 pl-5 text-sm"><li v-for="finding in otherFindings" :key="finding.code">{{ finding.message }}</li></ul>
  </div>
  <template v-if="assessmentFailed">
   <div v-if="closed" class="space-y-2 text-sm" data-test="assessment-closed">
    <p class="text-warning-700">{{ t(approved ? 'nonprofitDppo.readiness.approvedPeriod' : 'nonprofitDppo.readiness.closedPeriod') }}</p>
    <RouterLink v-if="!approved" :to="closing" :class="[btnOutline('neutral'), 'whitespace-nowrap']"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.clipboardCheck" /></svg>{{ t('nonprofitDppo.readiness.openClosing') }}</RouterLink>
   </div>
   <p v-else-if="needsConfirmation && !canManage" class="text-sm text-neutral-600" data-test="assessment-no-right">{{ t('nonprofitDppo.readiness.assessmentNoRight') }}</p>
   <p class="text-sm text-neutral-500">{{ t('nonprofitDppo.readiness.finalReturnHint') }}</p>
  </template>
  <p v-if="blocked && !closed" class="text-sm text-neutral-500" data-test="readiness-again">{{ t('nonprofitDppo.readiness.again') }}</p>
  <ActionBar :actions="actions" />
 </NonprofitDppoCard>
</template>
