<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { J6Draft, J6DraftEnvelope } from '@/api/nonprofitTaxJ6Types'
import type { PeriodFundingEntries, PeriodFundingKind, PeriodFundingReason } from '@/api/nonprofitTaxPeriodFunding'
import { nonprofitTaxPeriodRecordsApi, type PeriodRecordFunding } from '@/api/nonprofitTaxPeriodRecords'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { useToast } from '@/composables/useToast'
import J6PeriodCancelDialog from './J6PeriodCancelDialog.vue'
import J6PeriodFundingStep from './J6PeriodFundingStep.vue'
import { utcDateTimeLabel } from './j6Labels'
import { fundingContent, fundingKeyLabel, fundingReasonText, type FundingAction } from './j6PeriodFunding'

/** Fondy a vazby s důvodem a nápravou: použít, uložit znovu, převzít k úpravě, zrušit. */
export interface FundingListItem {
  kind: PeriodFundingKind; key: string; text: string; reasons: PeriodFundingReason[]; reasonCount: number
  conflicts?: string[]; error?: string; hint?: string; saved: PeriodRecordFunding | null; actions: FundingAction[]
}
const props = defineProps<{ supplierId: number; periodId: number; draft: J6Draft; items: FundingListItem[]; entries: PeriodFundingEntries
  /** Stav období, ze kterého seznam vznikl; zrušení ho ověří. */
  head: number; editable: boolean; busy: boolean }>()
const emit = defineEmits<{ changed: [envelope: J6DraftEnvelope]; done: []; failed: [error: unknown]; busy: [value: boolean] }>()
const { t, locale } = useI18n()
const toast = useToast()
const BUTTONS: Record<FundingAction, { icon: string; variant: 'primary' | 'success' | 'neutral' | 'danger' }> = {
  apply: { icon: ICONS.download, variant: 'primary' }, save: { icon: ICONS.archive, variant: 'success' },
  take: { icon: ICONS.edit, variant: 'neutral' }, cancel: { icon: ICONS.trash, variant: 'danger' },
}
const id = (item: FundingListItem) => item.kind + ':' + item.key + ':' + (item.saved?.id ?? '')
const step = ref<{ id: string; mode: 'save' | 'apply' | 'take' } | null>(null)
const cancelling = ref<FundingListItem | null>(null)
const saving = ref(false)
const list = useTemplateRef<HTMLElement>('list')
let gone = false
onBeforeUnmount(() => {
  gone = true
  if (saving.value) emit('busy', false)
})

watch([() => props.head, () => props.draft.id, () => props.draft.revision_no, () => props.editable], () => {
  step.value = null
  cancelling.value = null
})

function act(item: FundingListItem, action: FundingAction) {
  if (action === 'cancel') cancelling.value = item
  else step.value = { id: id(item), mode: action }
}
/** Fokus zpět na tlačítko, které krok otevřelo; po zápisu už záznam v seznamu být nemusí. */
async function close(index: number) {
  const mode = step.value?.mode
  step.value = null
  await nextTick()
  list.value?.children[index]?.querySelector<HTMLElement>(`[data-test="period-funding-${mode}"]`)?.focus()
}
async function cancel(note: string) {
  const record = cancelling.value?.saved
  if (!record || saving.value) return
  saving.value = true
  emit('busy', true)
  try {
    await nonprofitTaxPeriodRecordsApi.cancel(props.supplierId, props.periodId, { ids: [record.id], note, expected_head: props.head })
    if (gone) return
    toast.success(t('nonprofitTaxPeriodRecords.list.cancelled', { count: 1 }, 1))
    emit('done')
  } catch (value) { if (!gone) emit('failed', value) }
  finally {
    cancelling.value = null
    saving.value = false
    if (!gone) emit('busy', false)
  }
}
</script>

<template>
  <ul ref="list" class="space-y-2">
    <li v-for="(item, index) in props.items" :key="id(item)" data-test="period-funding-item" class="rounded border border-neutral-200 p-2 text-sm">
      <p class="break-words font-medium">{{ fundingKeyLabel(t, item.kind, item.key, props.entries) }}</p>
      <p class="text-xs text-neutral-600">{{ item.text }}</p>
      <p v-if="item.error" class="text-xs text-warning-700">{{ item.error }}</p>
      <ul v-if="item.reasons.length" data-test="period-funding-reasons" class="list-disc space-y-0.5 pl-4 text-xs">
        <li v-for="(reason, at) in item.reasons" :key="at" class="break-words">{{ fundingReasonText(t, reason, props.entries) }}</li>
      </ul>
      <p v-if="item.reasonCount > item.reasons.length" class="text-xs text-neutral-600">{{ t('nonprofitTaxPeriodRecords.moreItems', { shown: item.reasons.length, total: item.reasonCount }) }}</p>
      <p v-for="key in item.conflicts ?? []" :key="key" class="text-xs text-warning-700">{{ t('nonprofitTaxPeriodRecords.funding.conflictWith', { pool: fundingKeyLabel(t, 'pool', key, props.entries) }) }}</p>
      <p v-if="item.hint" data-test="period-funding-hint" class="text-xs text-neutral-700">{{ item.hint }}</p>
      <template v-if="item.saved">
        <p class="break-words text-xs">{{ t(item.saved.state === 'cancelled' ? 'nonprofitTaxPeriodRecords.funding.cancelledContent' : 'nonprofitTaxPeriodRecords.funding.savedContent', { content: fundingContent(t, locale, item.saved) }) }}
          ({{ item.saved.author ?? t('nonprofitTaxPeriodRecords.unknownAuthor') }}, {{ utcDateTimeLabel(locale, item.saved.created_at) }})</p>
        <p v-if="item.saved.state === 'cancelled' && item.saved.note" class="break-words text-xs">{{ t('nonprofitTaxPeriodRecords.cancelNote', { note: item.saved.note }) }}</p>
      </template>
      <div v-if="props.editable && item.actions.length && step?.id !== id(item)" class="mt-2 flex flex-wrap gap-2">
        <button v-for="action in item.actions" :key="action" type="button" :data-test="'period-funding-' + action" class="whitespace-nowrap" :class="btnOutline(BUTTONS[action].variant)" :disabled="props.busy" @click="act(item, action)">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="BUTTONS[action].icon" /></svg>{{ t('nonprofitTaxPeriodRecords.funding.actions.' + action) }}
        </button>
      </div>
      <J6PeriodFundingStep v-if="step?.id === id(item)" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="props.draft" :kind="item.kind" :record-key="item.key" :mode="step.mode" :record-id="item.saved?.id"
        :disabled="props.busy" @changed="value => emit('changed', value)" @done="emit('done')" @failed="value => emit('failed', value)" @busy="value => emit('busy', value)" @close="close(index)" />
    </li>
  </ul>
  <J6PeriodCancelDialog v-if="cancelling" :count="1" :busy="saving" @confirm="cancel" @cancel="saving ? undefined : cancelling = null">
    <p class="mt-2 text-sm font-medium">{{ fundingKeyLabel(t, cancelling.kind, cancelling.key, props.entries) }}</p>
    <p v-if="cancelling.kind === 'pool'" data-test="period-funding-cancel-links" class="mt-2 text-sm text-warning-700">{{ cancelling.saved?.record_kind === 'pool' && cancelling.saved.dependents ? t('nonprofitTaxPeriodRecords.funding.dependentLinks', { count: cancelling.saved.dependents }) : t('nonprofitTaxPeriodRecords.funding.cancelPool') }}</p>
  </J6PeriodCancelDialog>
</template>
