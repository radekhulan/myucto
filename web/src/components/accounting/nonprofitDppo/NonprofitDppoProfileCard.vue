<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import StepPanel from '@/components/ui/StepPanel.vue'
import FieldNote from '@/components/ui/FieldNote.vue'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import { formInput as input, formLabel, formTextarea as textarea } from '@/components/ui/formStyles'
import type { LegalKind, LegalOverview, LegalProfile } from '@/api/nonprofitDppoTypes'
import NonprofitDppoReview from './NonprofitDppoReview.vue'
import { periodLocked } from './nonprofitDppoPeriod'
import { dependsOnContributions, legalBasisOptions, type ProfileForm } from './nonprofitDppoForms'
const props = defineProps<{ legal: LegalOverview; canManage: boolean; editing: boolean; /** Kontrola profilu je hlavní akce obrazovky. */ primary: boolean; /** Oprava potvrzeného profilu je hlavní akce obrazovky. */ editPrimary: boolean; incomplete: 'fields' | 'activity' | null; confirmPrimary: boolean; locked: boolean; busy: boolean; uncertain: boolean; review: { profile: Pick<LegalProfile, 'kind' | 'entity_type' | 'main_activity_nonbusiness' | 'legal_basis' | 'evidence'>; reason: string } | null; /** Proč ověření připravenosti profil odmítlo. */ problem?: string; error?: string; notice?: string }>()
const form = defineModel<ProfileForm>('form', { required: true }), acknowledged = defineModel<boolean>('acknowledged', { required: true })
const emit = defineEmits<{ edit: []; cancel: []; review: []; confirm: [] }>()
const { t } = useI18n()
const closed = computed(() => periodLocked(props.legal.period))
const writable = computed(() => props.canManage && props.legal.capabilities.can_confirm === true && !closed.value)
const formShown = computed(() => props.canManage && (props.editing || !props.legal.latest))
const actions = computed<ActionItem[]>(() => [
 { key: 'review-profile', label: t('nonprofitDppo.reviewProfile'), icon: 'eye', variant: 'primary', tier: props.primary ? 'primary' : 'secondary', show: formShown.value && !props.review, disabled: props.locked || !writable.value, run: () => emit('review') },
 { key: 'cancel-profile', label: t('common.cancel'), icon: 'x', variant: 'neutral', tier: 'secondary', show: formShown.value && props.editing, disabled: props.locked, run: () => emit('cancel') },
 { key: 'edit-profile', label: t('nonprofitDppo.editProfile'), icon: 'edit', variant: props.editPrimary ? 'primary' : 'neutral', tier: props.editPrimary ? 'primary' : 'secondary', show: !formShown.value && props.canManage && !closed.value, expanded: false, disabled: props.locked, run: () => emit('edit') },
])
/** Jen postavení, která server pro zvolenou formu přijme; bez formy všechna. */
const kindsOf = (entity: string): LegalKind[] => props.legal.allowed_kinds?.[entity] ?? props.legal.kinds
/** Forma, kterou by server teď nepřijal s žádným postavením (třeba spolek u SVJ), se nenabízí; uložená zůstane vidět. */
const entities = computed(() => props.legal.entity_types.filter(entity => entity === form.value.entity || kindsOf(entity).length))
const kinds = computed(() => kindsOf(form.value.entity))
const bases = computed(() => legalBasisOptions(form.value.entity, form.value.kind))
const OTHER = 'other'
/** Uživatel zvolil vlastní text; dřív uložený text, který v seznamu není, se pozná sám. */
const ownBasis = ref(false)
watch(() => props.editing, () => { ownBasis.value = false; choiceReset.value = false })
const basisChoice = computed(() => ownBasis.value || (form.value.legalBasis && !bases.value.includes(form.value.legalBasis)) ? OTHER : form.value.legalBasis)
/** Změna formy nebo postavení zrušila volbu, která k nim už nepatří. */
const choiceReset = ref(false)
function change(next: { entity?: string; kind?: LegalKind | '' }) {
 const listed = bases.value.includes(form.value.legalBasis), before = form.value.kind
 choiceReset.value = false
 Object.assign(form.value, next)
 if (next.entity !== undefined && !(form.value.kind && kinds.value.includes(form.value.kind))) {
  form.value.kind = form.value.entity && kinds.value.length === 1 ? kinds.value[0]! : ''
  choiceReset.value = Boolean(before)
 }
 if (listed && !bases.value.includes(form.value.legalBasis)) { form.value.legalBasis = ''; choiceReset.value = true }
}
function chooseBasis(value: string) {
 ownBasis.value = value === OTHER
 if (value !== OTHER) form.value.legalBasis = value
 else if (bases.value.includes(form.value.legalBasis)) form.value.legalBasis = ''
}
/** Uložené postavení, které už server pro formu nepřijme, je potřeba vybrat znovu. */
const missingKind = computed(() => props.incomplete === 'fields' && (!form.value.kind || !kinds.value.includes(form.value.kind)))
const missing = (value: string) => props.incomplete === 'fields' && !value.trim()
/** Rekapitulace před potvrzením, včetně hodnot, které formulář jen zaškrtává. */
const recap = computed(() => props.review ? [
 { key: 'entity', label: t('nonprofitDppo.entity'), value: t(`nonprofitDppo.entities.${props.review.profile.entity_type}`) },
 { key: 'kind', label: t('nonprofitDppo.kind'), value: t(`nonprofitDppo.kinds.${props.review.profile.kind}`) },
 { key: 'mainActivity', label: t('nonprofitDppo.mainActivity'), value: t('nonprofitDppo.mainActivityNonbusiness') },
 { key: 'legalBasis', label: t('nonprofitDppo.legalBasis'), value: props.review.profile.legal_basis },
 { key: 'evidence', label: t('nonprofitDppo.evidence'), value: props.review.profile.evidence },
 { key: 'reason', label: t('nonprofitDppo.reason'), value: props.review.reason },
] : [])
</script>
<template>
 <StepPanel data-step="profile" :title="t('nonprofitTaxProgress.steps.profile')" :description="t('nonprofitDppo.profileHelp')" :error="error" :notice="notice">
  <div v-if="legal.latest" class="text-sm">
   <p data-test="revision" class="font-medium">{{ t(`nonprofitDppo.entities.${legal.latest.profile.entity_type}`) }} · {{ t(`nonprofitDppo.kinds.${legal.latest.profile.kind}`) }} · {{ t('nonprofitDppo.revision', { n: legal.latest.revision_no }) }}</p>
   <p class="break-words text-neutral-600">{{ legal.latest.profile.legal_basis }}</p>
  </div>
  <p v-if="problem" class="text-sm text-warning-700" data-test="profile-problem">{{ problem }}</p>
  <p v-if="closed" class="text-sm text-warning-700" data-test="profile-closed">{{ t('nonprofitDppo.profileClosed') }}</p>
  <p v-else-if="!canManage && !legal.latest" class="text-sm text-neutral-500" data-test="profile-no-right">{{ t('nonprofitDppo.profileNoRight') }}</p>
  <template v-if="formShown">
   <fieldset :disabled="locked || !writable" class="grid min-w-0 gap-4 md:grid-cols-2">
    <label :class="formLabel"><span>{{ t('nonprofitDppo.entity') }}<RequiredMark /></span><select :value="form.entity" data-field="entity" :aria-invalid="missing(form.entity) || undefined" :class="input" @change="change({ entity: ($event.target as HTMLSelectElement).value })"><option value="">{{ t('nonprofitDppo.choose') }}</option><option v-for="value in entities" :key="value" :value="value">{{ t(`nonprofitDppo.entities.${value}`) }}</option></select><FieldNote :error="missing(form.entity) ? t('nonprofitTaxJ6.fieldRequired') : null" /></label>
    <label :class="formLabel"><span>{{ t('nonprofitDppo.kind') }}<RequiredMark /></span><select :value="form.kind" data-field="kind" :aria-invalid="missingKind || undefined" :class="input" @change="change({ kind: ($event.target as HTMLSelectElement).value as LegalKind | '' })"><option value="">{{ t('nonprofitDppo.choose') }}</option><option v-if="form.kind && !kinds.includes(form.kind)" :value="form.kind" disabled>{{ t(`nonprofitDppo.kinds.${form.kind}`) }}</option><option v-for="value in kinds" :key="value" :value="value">{{ t(`nonprofitDppo.kinds.${value}`) }}</option></select><FieldNote :error="missingKind ? t('nonprofitTaxJ6.fieldRequired') : null" /></label>
    <p v-if="choiceReset" role="status" class="text-sm text-warning-700 md:col-span-2" data-test="profile-choice-reset">{{ t('nonprofitDppo.profileChoiceReset') }}</p>
    <label class="flex items-start gap-2 text-sm md:col-span-2"><input v-model="form.nonbusiness" data-field="main-activity" type="checkbox" class="mt-1" :aria-invalid="incomplete === 'activity' || undefined" /><span>{{ t('nonprofitDppo.nonbusiness') }}<RequiredMark /></span></label>
    <div class="space-y-3">
     <label v-if="bases.length" :class="formLabel"><span>{{ t('nonprofitDppo.legalBasis') }}<RequiredMark /></span><select :value="basisChoice" data-field="legal-basis-choice" :aria-invalid="basisChoice !== OTHER && missing(form.legalBasis) || undefined" :class="input" @change="chooseBasis(($event.target as HTMLSelectElement).value)"><option value="">{{ t('nonprofitDppo.choose') }}</option><option v-for="value in bases" :key="value" :value="value">{{ value }}</option><option :value="OTHER">{{ t('nonprofitDppo.legalBasisOther') }}</option></select><FieldNote :error="basisChoice !== OTHER && missing(form.legalBasis) ? t('nonprofitTaxJ6.fieldRequired') : null" /></label>
     <label v-if="!bases.length || basisChoice === OTHER" :class="formLabel"><span>{{ t(bases.length ? 'nonprofitDppo.legalBasisOwn' : 'nonprofitDppo.legalBasis') }}<RequiredMark /></span><textarea v-model="form.legalBasis" data-field="legal-basis" :aria-invalid="missing(form.legalBasis) || undefined" :class="textarea" /><FieldNote :error="missing(form.legalBasis) ? t('nonprofitTaxJ6.fieldRequired') : null" /></label>
     <p v-if="dependsOnContributions(form.entity)" class="text-sm text-neutral-500" data-test="legal-basis-contributions">{{ t('nonprofitDppo.legalBasisContributions') }}</p>
    </div>
    <label :class="formLabel"><span>{{ t('nonprofitDppo.evidence') }}<RequiredMark /></span><textarea v-model="form.evidence" data-field="profile-evidence" :aria-invalid="missing(form.evidence) || undefined" :class="textarea" /><FieldNote :error="missing(form.evidence) ? t('nonprofitTaxJ6.fieldRequired') : null" /></label>
    <label :class="[formLabel, 'md:col-span-2']"><span>{{ t('nonprofitDppo.reason') }}<RequiredMark /></span><textarea v-model="form.reason" data-field="profile-reason" :aria-invalid="missing(form.reason) || undefined" :class="textarea" /><FieldNote :error="missing(form.reason) ? t('nonprofitTaxJ6.fieldRequired') : null" /></label>
   </fieldset>
   <p v-if="incomplete" role="status" class="text-sm text-warning-700" data-test="profile-incomplete">{{ t(incomplete === 'activity' ? 'nonprofitDppo.profileActivity' : 'nonprofitDppo.profileIncomplete') }}</p>
  </template>
  <ActionBar align-start :actions="actions" />
  <NonprofitDppoReview v-if="review" :rows="recap" v-model:acknowledged="acknowledged" :busy="busy" :locked="locked" :uncertain="uncertain" :primary="confirmPrimary" :can-confirm="canManage" @confirm="emit('confirm')" />
 </StepPanel>
</template>
