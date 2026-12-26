<script setup lang="ts">
import { computed, onMounted, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { J6Draft, J6DraftEnvelope } from '@/api/nonprofitTaxJ6Types'
import { nonprofitTaxPeriodFundingApi, type PeriodFundingMissing } from '@/api/nonprofitTaxPeriodFunding'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import J6PeriodFundingItems, { type FundingListItem } from './J6PeriodFundingItems.vue'
import { unusedActions, waitsForOthers } from './j6PeriodFunding'

/**
 * Fondy a vazby uložené k období, které koncept nepoužívá v platné podobě. Výpočet by je mlčky vynechal, proto je ukazuje
 * panel Financování trvale a náhled před potvrzením.
 */
const props = defineProps<{ supplierId: number; periodId: number; draft: J6Draft; editable: boolean; busy: boolean
  /** Seznam z náhledu výpočtu; bez něj si ho komponenta načte sama. */
  initial?: PeriodFundingMissing
  /** Změnou se seznam načte znovu. */
  reloadToken?: number }>()
const emit = defineEmits<{ changed: [envelope: J6DraftEnvelope]; done: []; failed: [error: unknown]; busy: [value: boolean] }>()
const { t } = useI18n()
const list = shallowRef<PeriodFundingMissing | null>(props.initial ?? null)
const loading = ref(false)
let ticket = 0

const items = computed<FundingListItem[]>(() => (list.value?.rows ?? []).map(row => ({ kind: row.record_kind, key: row.record_key,
  text: t('nonprofitTaxPeriodRecords.funding.unused.' + (row.reason === 'outdated' && row.saved?.state !== 'active' ? 'outdated_cancelled' : row.reason)),
  hint: waitsForOthers(row.reasons) ? t('nonprofitTaxPeriodRecords.funding.waits') : undefined,
  reasons: row.reasons, reasonCount: row.reason_count, saved: row.saved, actions: unusedActions(row) })))

async function load(offset = 0) {
  const current = ++ticket
  loading.value = true
  try {
    const page = await nonprofitTaxPeriodFundingApi.missing(props.supplierId, props.periodId, props.draft.id, offset)
    if (current !== ticket) return
    // Seznam se mezi stránkami změnil: začne se znovu, aby se nesložil ze dvou stavů.
    if (offset && list.value && page.hash !== list.value.hash) return void load()
    list.value = offset && list.value ? { ...page, rows: [...list.value.rows, ...page.rows], entries: { ...list.value.entries, ...page.entries } } : page
  } catch (value) { if (current === ticket) emit('failed', value) }
  finally { if (current === ticket) loading.value = false }
}
onMounted(() => { if (!props.initial) void load() })
watch(() => props.initial, value => { if (value) { ticket++; list.value = value } })
watch(() => [props.draft.revision_no, props.reloadToken], () => { if (!props.initial) void load() })
function done() {
  if (!props.initial) void load()
  emit('done')
}
</script>

<template>
  <section v-if="list?.count" data-test="period-funding-missing" class="space-y-2 rounded-lg border border-warning-300 bg-surface p-4">
    <h3 class="font-medium text-warning-800">{{ t('nonprofitTaxPeriodRecords.funding.unused.title', { count: list.count }) }}</h3>
    <p class="text-sm text-neutral-700">{{ t('nonprofitTaxPeriodRecords.funding.unused.help') }}</p>
    <J6PeriodFundingItems :supplier-id="props.supplierId" :period-id="props.periodId" :draft="props.draft" :items="items" :entries="list.entries" :head="list.head" :editable="props.editable" :busy="props.busy || loading"
      @changed="value => emit('changed', value)" @done="done" @failed="value => emit('failed', value)" @busy="value => emit('busy', value)" />
    <button v-if="list.next !== null" type="button" data-test="period-funding-more" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading" @click="load(list.next)">
      <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxPeriodRecords.list.more') }}
    </button>
  </section>
</template>
