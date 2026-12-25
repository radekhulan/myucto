<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import CheckTable, { type CheckTableRow } from '@/components/ui/CheckTable.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import StepPanel from '@/components/ui/StepPanel.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import type { LegalOverview, ReadinessStep } from '@/api/nonprofitDppoTypes'
import { PENDING_RESULT_CODE, resultDecisionLink } from '@/utils/resultDecisionLink'
import { SOURCES_INCOMPLETE_CODE, firstFailedStep, type NextStep } from './nonprofitDppoNextStep'
import { periodLocked } from './nonprofitDppoPeriod'
const props = defineProps<{ legal: LegalOverview; supported: boolean; canManage: boolean; canWriteAccounting: boolean; /** Hlavní akce obrazovky: ověření, nebo oprava u řádku, který ověření zastavil. */ nextStep: NextStep; locked: boolean; loading: boolean; /** Počet řádků se zjištěním; null = nezjištěn. */ findingCount: number | null; /** Počet zjištění na těch řádcích, jak ho uvádí daňové posouzení. */ findingTotal: number; /** Použití úspory změnilo základ daně. */ recheck: boolean; error?: string; notice?: string }>()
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
 // Chybějící akceptace nebo formulář výpočtu nebrání, brzdí až dokončení: důvod nese krok Přiznání.
 const later = props.supported ? caps.value.operations?.finalize?.code : null
 return caps.value.preparation_findings.filter(finding => !shown.has(finding.code) && (!later || finding.code !== later) && finding.message !== intro)
})
type Row = CheckTableRow & { step: ReadinessStep | null }
const SEVERITY = { ok: 'ok', failed: 'error', not_evaluated: 'pending' } as const
const rows = computed<Row[]>(() => [
 ...steps.value.map((step): Row => ({ key: step.step, label: t(`nonprofitDppo.readiness.steps.${step.step}`), severity: SEVERITY[step.status], step })),
 ...otherFindings.value.map((finding): Row => ({ key: finding.code || finding.message, label: finding.message, severity: 'error', step: null })),
])
/** Oprava na řadě má plné tlačítko, jen u řádku, kterým se začíná; stejný krok má na řadě i seznam vlevo. */
const main = computed(() => ['findings', 'assessment', 'resultDecision', 'editProfile'].includes(props.nextStep) ? firstFailedStep(steps.value)?.step : undefined)
const fixClass = (step: ReadinessStep) => [step.step === main.value ? btnFilled('primary') : btnOutline('primary'), 'whitespace-nowrap']
/** Daňové posouzení počítá zjištění, tady jde o řádky; bez obou čísel by si obrazovky zdánlivě odporovaly. */
const findingText = computed(() => props.findingCount === null ? '' : [t('nonprofitDppo.readiness.findingCount', { n: props.findingCount }, props.findingCount),
 props.findingTotal > props.findingCount ? t('nonprofitDppo.readiness.findingTotal', { count: props.findingTotal }, props.findingTotal) : ''].filter(Boolean).join(' '))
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
const actions = computed<ActionItem[]>(() => [{ key: 'check-readiness', label: t(checked.value ? 'nonprofitDppo.checkAgain' : 'nonprofitDppo.checkReadiness'), icon: 'search', variant: props.nextStep === 'check' ? 'primary' : 'neutral', tier: props.nextStep === 'check' ? 'primary' : 'secondary', disabled: props.locked, loading: props.loading, run: () => emit('check') }])
</script>
<template>
 <StepPanel data-step="readiness" :error="error" :notice="notice" :title="t('nonprofitTaxProgress.steps.readiness')" :description="t('nonprofitDppo.readiness.help')">
  <ActionBar align-start :actions="actions" />
  <p v-if="!supported" class="text-sm text-warning-700" data-test="period-unsupported">{{ caps.operations?.compute?.message }}</p>
  <p v-else-if="recheck && !checked" role="status" class="text-sm text-warning-700" data-test="readiness-recheck">{{ t('nonprofitDppo.readiness.recheckSavings') }}</p>
  <EmptyState v-else-if="caps.readiness_checked === false && caps.native_dppo" dense accent="neutral" icon="clipboardCheck" :title="t('nonprofitDppo.readinessPending')" data-test="readiness-pending" />
  <div role="status">
   <CheckTable v-if="rows.length" :rows="rows" data-test="readiness-steps">
    <template #value="{ row: { step } }">
     <div v-if="step" class="space-y-1.5">
      <p v-if="step.status === 'failed' && isAssessment(step) && findingCount" class="font-medium" data-test="finding-count">{{ findingText }}</p>
      <p v-if="step.message">{{ step.message }}</p>
      <p v-if="step.step === 'profile_match' && step.pinned_profile_revision != null && step.current_profile_revision != null && step.pinned_profile_revision !== step.current_profile_revision" data-test="readiness-profile-revisions" class="text-neutral-600">{{ t('nonprofitDppo.readiness.profileRevisions', { pinned: step.pinned_profile_revision, current: step.current_profile_revision }) }}</p>
      <RouterLink v-if="step.status === 'failed' && link(step)" :to="link(step)!.to" data-test="readiness-link" :class="fixClass(step)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.edit" /></svg>{{ link(step)!.label }}</RouterLink>
      <button v-else-if="step.status === 'failed' && step.step === 'legal_profile'" type="button" data-test="readiness-profile" :class="fixClass(step)" @click="emit('profile')"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.edit" /></svg>{{ t('nonprofitDppo.readiness.links.legal_profile') }}</button>
     </div>
    </template>
   </CheckTable>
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
 </StepPanel>
</template>
