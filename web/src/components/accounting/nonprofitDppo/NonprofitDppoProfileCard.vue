<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import { formInput as input, formLabel, formTextarea as textarea } from '@/components/ui/formStyles'
import type { LegalOverview, LegalProfile } from '@/api/nonprofitDppoTypes'
import NonprofitDppoCard from './NonprofitDppoCard.vue'
import NonprofitDppoReview from './NonprofitDppoReview.vue'
import { periodLocked } from './nonprofitDppoPeriod'
import type { ProfileForm } from './nonprofitDppoForms'
const props = defineProps<{ legal: LegalOverview; canManage: boolean; editing: boolean; /** Kontrola profilu je hlavní akce obrazovky. */ primary: boolean; incomplete: boolean; confirmPrimary: boolean; locked: boolean; busy: boolean; uncertain: boolean; review: { profile: Pick<LegalProfile, 'kind' | 'entity_type' | 'legal_basis' | 'evidence'>; reason: string } | null; error?: string }>()
const form = defineModel<ProfileForm>('form', { required: true }), acknowledged = defineModel<boolean>('acknowledged', { required: true })
const emit = defineEmits<{ edit: []; cancel: []; review: []; confirm: [] }>()
const { t } = useI18n()
const closed = computed(() => periodLocked(props.legal.period))
const writable = computed(() => props.canManage && props.legal.capabilities.can_confirm === true && !closed.value)
const formShown = computed(() => props.canManage && (props.editing || !props.legal.latest))
const actions = computed<ActionItem[]>(() => [
 { key: 'review-profile', label: t('nonprofitDppo.reviewProfile'), icon: 'eye', variant: 'primary', tier: props.primary ? 'primary' : 'secondary', show: formShown.value && !props.review, disabled: props.locked || !writable.value, run: () => emit('review') },
 { key: 'cancel-profile', label: t('common.cancel'), icon: 'x', variant: 'neutral', tier: 'secondary', show: formShown.value && props.editing, disabled: props.locked, run: () => emit('cancel') },
 { key: 'edit-profile', label: t('nonprofitDppo.editProfile'), icon: 'edit', variant: 'neutral', tier: 'secondary', show: !formShown.value && props.canManage && !closed.value, expanded: false, disabled: props.locked, run: () => emit('edit') },
])
</script>
<template>
 <NonprofitDppoCard step="profile" :number="1" :title="t('nonprofitDppo.profile')" :state="legal.latest ? 'done' : 'attention'" :state-label="t(legal.latest ? 'nonprofitDppo.profileState.confirmed' : 'nonprofitDppo.profileState.missing')" :error="error">
  <div v-if="legal.latest" class="text-sm">
   <p data-test="revision" class="font-medium">{{ t(`nonprofitDppo.entities.${legal.latest.profile.entity_type}`) }} · {{ t(`nonprofitDppo.kinds.${legal.latest.profile.kind}`) }} · {{ t('nonprofitDppo.revision', { n: legal.latest.revision_no }) }}</p>
   <p class="break-words text-neutral-600">{{ legal.latest.profile.legal_basis }}</p>
  </div>
  <p v-if="closed" class="text-sm text-warning-700" data-test="profile-closed">{{ t('nonprofitDppo.profileClosed') }}</p>
  <p v-else-if="!canManage && !legal.latest" class="text-sm text-neutral-500" data-test="profile-no-right">{{ t('nonprofitDppo.profileNoRight') }}</p>
  <template v-if="formShown">
   <p class="text-sm text-neutral-500">{{ t('nonprofitDppo.profileHelp') }}</p>
   <fieldset :disabled="locked || !writable" class="grid min-w-0 gap-4 md:grid-cols-2">
    <label :class="formLabel">{{ t('nonprofitDppo.entity') }}<select v-model="form.entity" data-field="entity" :class="input"><option value="">{{ t('nonprofitDppo.choose') }}</option><option v-for="value in legal.entity_types" :key="value" :value="value">{{ t(`nonprofitDppo.entities.${value}`) }}</option></select></label>
    <label :class="formLabel">{{ t('nonprofitDppo.kind') }}<select v-model="form.kind" data-field="kind" :class="input"><option value="">{{ t('nonprofitDppo.choose') }}</option><option v-for="value in legal.kinds" :key="value" :value="value">{{ t(`nonprofitDppo.kinds.${value}`) }}</option></select></label>
    <label class="flex items-start gap-2 md:col-span-2"><input v-model="form.nonbusiness" data-field="main-activity" type="checkbox" class="mt-1" />{{ t('nonprofitDppo.nonbusiness') }}</label>
    <label :class="formLabel">{{ t('nonprofitDppo.legalBasis') }}<textarea v-model="form.legalBasis" data-field="legal-basis" :class="textarea" /></label>
    <label :class="formLabel">{{ t('nonprofitDppo.evidence') }}<textarea v-model="form.evidence" data-field="profile-evidence" :class="textarea" /></label>
    <label :class="[formLabel, 'md:col-span-2']">{{ t('nonprofitDppo.reason') }}<textarea v-model="form.reason" data-field="profile-reason" :class="textarea" /></label>
   </fieldset>
   <p v-if="incomplete" role="status" class="text-sm text-warning-700" data-test="profile-incomplete">{{ t('nonprofitDppo.profileIncomplete') }}</p>
  </template>
  <ActionBar :actions="actions" />
  <NonprofitDppoReview v-if="review" v-model:acknowledged="acknowledged" :busy="busy" :locked="locked" :uncertain="uncertain" :primary="confirmPrimary" :can-confirm="canManage" @confirm="emit('confirm')">
   <p>{{ t(`nonprofitDppo.entities.${review.profile.entity_type}`) }} · {{ t(`nonprofitDppo.kinds.${review.profile.kind}`) }}</p><p class="break-words">{{ review.profile.legal_basis }}</p><p class="break-words">{{ review.profile.evidence }}</p><p class="break-words">{{ review.reason }}</p>
  </NonprofitDppoReview>
 </NonprofitDppoCard>
</template>
