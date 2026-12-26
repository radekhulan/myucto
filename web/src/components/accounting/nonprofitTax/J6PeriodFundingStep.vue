<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6Draft, J6DraftEnvelope } from '@/api/nonprofitTaxJ6Types'
import { nonprofitTaxPeriodFundingApi, type PeriodFundingKind, type PeriodFundingPlan, type PeriodFundingTakePlan } from '@/api/nonprofitTaxPeriodFunding'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formSubBox } from '@/components/ui/formStyles'
import { useToast } from '@/composables/useToast'
import { money } from './j6Labels'
import { fundingContent, fundingKeyLabel, fundingLineLabel, fundingReasonText } from './j6PeriodFunding'
import { periodErrorMessage } from './j6PeriodRecords'

/**
 * Jeden fond nebo vazba: uložit k období, použít uložený, nebo převzít uložený obsah k úpravě. Nejdřív ukáže, co se stane
 * a co se od uložení změnilo, zapíše až po potvrzení.
 */
const props = defineProps<{ supplierId: number; periodId: number; draft: J6Draft; kind: PeriodFundingKind; recordKey: string; mode: 'save' | 'apply' | 'take'
  /** Uložená verze k převzetí. */
  recordId?: number; disabled?: boolean }>()
const emit = defineEmits<{
  /** Koncept po použití nebo převzetí. */
  changed: [envelope: J6DraftEnvelope]
  /** Hotovo beze změny obsahu konceptu: změnil se jen stav proti období. */
  done: []
  failed: [error: unknown]; busy: [value: boolean]; close: []
}>()
const { t, te, locale } = useI18n()
const toast = useToast()
const plan = shallowRef<PeriodFundingPlan | null>(null)
/** Zápis nic neprovedl. */
const idle = ref(false)
const taking = shallowRef<PeriodFundingTakePlan | null>(null)
const failure = shallowRef<unknown>(null)
const running = ref(false)
const root = useTemplateRef<HTMLElement>('root')
let gone = false

const item = computed(() => plan.value?.items.find(row => row.record_key === props.recordKey) ?? null)
/** Třídy, u kterých samotný záznam radí jinak než náhled celého konceptu. */
const SINGLE = ['apply:confirm', 'apply:conflict']
const name = computed(() => item.value?.class ?? Object.keys(plan.value?.counts ?? {})[0] ?? '')
const entries = computed(() => plan.value?.entries ?? taking.value?.entries)
const runnable = computed(() => props.mode === 'take' ? !!taking.value && !taking.value.conflicts.length : (plan.value?.changes ?? 0) > 0)
const cost = computed(() => {
  const { saved, current } = taking.value?.cost ?? {}
  return saved && current && (saved.deductible_cents !== current.deductible_cents || saved.released_cents !== current.released_cents) ? { saved, current } : null
})
const amount = (cents: number | null) => cents === null ? t('nonprofitTaxPeriodRecords.funding.noAmount') : money(locale.value, cents)

onMounted(async () => {
  // Tlačítko, které krok otevřelo, zmizelo; bez přesunu by klávesnice začínala od začátku stránky.
  root.value?.focus()
  try {
    const { supplierId, periodId, draft, kind, recordKey, mode, recordId } = props
    if (mode === 'take') taking.value = await nonprofitTaxPeriodFundingApi.takePlan(supplierId, periodId, draft.id, { revision: draft.revision_no, record_id: recordId! })
    else plan.value = await nonprofitTaxPeriodFundingApi.plan(supplierId, periodId, draft.id, kind, mode, { revision: draft.revision_no, replace: true, key: recordKey })
  } catch (value) { failure.value = value }
})
onBeforeUnmount(() => {
  gone = true
  if (running.value) emit('busy', false)
})

async function run() {
  if (running.value || props.disabled || !runnable.value) return
  const { supplierId, periodId, draft, kind, recordKey: key, mode, recordId } = props
  running.value = true
  emit('busy', true)
  let written = false
  let revision = draft.revision_no
  const reload = async () => {
    if (revision !== draft.revision_no) emit('changed', await nonprofitTaxJ6Api.getDraft(supplierId, periodId, draft.id))
    else emit('done')
  }
  try {
    if (mode === 'take') {
      revision = (await nonprofitTaxPeriodFundingApi.take(supplierId, periodId, draft.id, { revision, record_id: recordId!, replace: taking.value!.replaces, expected_head: taking.value!.head })).revision
    } else {
      let head = plan.value!.head
      let left: number
      do {
        const step = await nonprofitTaxPeriodFundingApi.write(supplierId, periodId, draft.id, kind, mode, { revision, replace: true, key, expected_head: head, check: plan.value!.check })
        if (!step.done && step.revision === revision) {
          // Podklady se od náhledu změnily a zápis nic neprovedl: místo hlášení o úspěchu ukázat důvod.
          if (gone) return
          plan.value = { ...step, changes: 0, check: plan.value!.check }
          idle.value = !written
          if (written) await reload()
          return
        }
        ;({ revision, head } = step)
        written = true
        left = step.remaining
      } while (left > 0)
    }
    written = true
    if (gone) return
    toast.success(t(`nonprofitTaxPeriodRecords.funding.${mode}.` + (name.value === 'removed' ? 'doneRemoved' : 'done')))
    await reload()
    emit('close')
  } catch (value) {
    failure.value = value
    emit('failed', value)
    // Část zápisu platí: další pokus potřebuje dnešní stav.
    if (written && !gone) await reload().catch(() => emit('done'))
  } finally {
    running.value = false
    if (!gone) emit('busy', false)
  }
}
</script>

<template>
  <div ref="root" tabindex="-1" data-test="period-funding-step" class="mt-2 space-y-2 text-sm focus:outline-none" :class="formSubBox">
    <p class="font-medium">{{ t(`nonprofitTaxPeriodRecords.funding.${props.mode}.title`) }}: {{ fundingKeyLabel(t, props.kind, props.recordKey, entries) }}</p>
    <p v-if="!plan && !taking && !failure" role="status" class="text-neutral-600">{{ t('nonprofitTaxJ6.loading') }}</p>
    <p v-if="failure" role="alert" data-test="period-funding-step-error" class="text-danger-700">{{ periodErrorMessage(t, te, failure) }}</p>

    <p v-if="idle" role="alert" data-test="period-funding-step-idle" class="text-warning-700">{{ t('nonprofitTaxPeriodRecords.funding.unchanged') }}</p>
    <template v-if="plan">
      <p v-if="name" data-test="period-funding-step-class">{{ t(`nonprofitTaxPeriodRecords.funding.${props.mode}.${SINGLE.includes(props.mode + ':' + name) ? 'single' : 'one'}.${name}`) }}</p>
      <p v-if="item?.error" class="text-warning-700">{{ item.error.message }}</p>
      <ul v-if="item?.reasons.length" class="list-disc space-y-0.5 pl-4 text-xs">
        <li v-for="(reason, index) in item.reasons" :key="index">{{ fundingReasonText(t, reason, entries) }}</li>
      </ul>
      <p v-for="key in item?.conflicts ?? []" :key="key" class="text-xs text-warning-700">{{ t('nonprofitTaxPeriodRecords.funding.conflictWith', { pool: fundingKeyLabel(t, 'pool', key, entries) }) }}</p>
      <p v-if="item?.saved && props.mode === 'save' && name === 'overwrite'" class="text-xs">{{ t('nonprofitTaxPeriodRecords.funding.savedContent', { content: fundingContent(t, locale, item.saved) }) }}</p>
    </template>

    <template v-if="taking">
      <p class="text-xs">{{ fundingContent(t, locale, taking.record) }}</p>
      <template v-if="taking.change_count">
        <p>{{ t('nonprofitTaxPeriodRecords.funding.take.changes', { count: taking.change_count }) }}</p>
        <ul data-test="period-funding-changes" class="list-disc space-y-0.5 pl-4 text-xs">
          <li v-for="(change, index) in taking.changes" :key="index">{{ fundingReasonText(t, change, entries) }}
            <span v-if="change.source_id" class="font-mono">{{ amount(change.saved_cents) }} → {{ amount(change.current_cents) }}</span></li>
        </ul>
        <p v-if="taking.change_count > taking.changes.length" class="text-xs text-neutral-600">{{ t('nonprofitTaxPeriodRecords.moreItems', { shown: taking.changes.length, total: taking.change_count }) }}</p>
      </template>
      <p v-else>{{ t('nonprofitTaxPeriodRecords.funding.take.noChanges') }}</p>
      <p v-if="cost" data-test="period-funding-cost" class="text-xs text-warning-700">{{ t('nonprofitTaxPeriodRecords.funding.take.cost', { deductible: amount(cost.saved.deductible_cents), deductibleNow: amount(cost.current.deductible_cents), released: amount(cost.saved.released_cents), releasedNow: amount(cost.current.released_cents) }) }}</p>
      <p v-for="key in taking.conflicts" :key="key" data-test="period-funding-take-conflict" class="text-warning-700">{{ t('nonprofitTaxPeriodRecords.funding.conflictWith', { pool: fundingLineLabel(t, key.split('|')[1] ?? '', entries) }) }}</p>
      <p v-if="taking.replaces" data-test="period-funding-take-replaces" class="text-warning-700">{{ t('nonprofitTaxPeriodRecords.funding.take.replaces') }}</p>
    </template>

    <div class="flex flex-wrap gap-2">
      <button v-if="runnable" type="button" data-test="period-funding-run" class="whitespace-nowrap" :class="btnFilled(props.mode === 'save' ? 'success' : 'primary')" :disabled="running || props.disabled" @click="run">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t(`nonprofitTaxPeriodRecords.funding.${props.mode}.` + (name === 'removed' ? 'runRemove' : name === 'overwrite' || name === 'replace' || taking?.replaces ? 'runReplace' : 'run')) }}
      </button>
      <button type="button" data-test="period-funding-close" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="running" @click="emit('close')">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t(runnable ? 'common.cancel' : 'common.close') }}
      </button>
    </div>
  </div>
</template>
