<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ICONS } from '@/components/ui/buttonStyles'
import PosPairedDisplayShell from './PosPairedDisplayShell.vue'
import { readPosDisplaySnapshot } from './posCustomerDisplayProtocol'
import { usePosDisplayReceiver } from './usePosDisplayReceiver'

const { t, locale } = useI18n()
const { snapshot, hasBinding, disconnected } = usePosDisplayReceiver('customer', readPosDisplaySnapshot)
const linesList = ref<HTMLOListElement>()
const currency = computed(() => new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }))
const quantities = computed(() => new Intl.NumberFormat(locale.value, { maximumFractionDigits: 3 }))

watch(() => snapshot.value?.lines.length, (next, previous) => {
  if (next !== undefined && next > (previous ?? 0) && linesList.value) linesList.value.scrollTop = linesList.value.scrollHeight
}, { flush: 'post' })
</script>

<template>
  <PosPairedDisplayShell :title="t('pos.display_title')">
    <section v-if="snapshot?.phase === 'sale' || snapshot?.phase === 'payment'"
      class="flex min-h-0 flex-1 flex-col overflow-hidden rounded-xl border border-neutral-200 bg-surface">
      <ol ref="linesList" :aria-label="t('pos.display_items')" class="min-h-0 flex-1 divide-y divide-neutral-200 overflow-y-auto overscroll-contain px-3 sm:px-6">
        <li v-for="(line, index) in snapshot.lines" :key="index"
          class="grid min-w-0 grid-cols-[auto_minmax(0,1fr)_auto] items-baseline gap-2 py-3 sm:gap-4 sm:py-4">
          <span class="tabular-nums text-neutral-600">{{ quantities.format(line.quantity) }} ×</span>
          <strong class="min-w-0 break-words leading-snug sm:text-xl">{{ line.label }}</strong>
          <span class="text-right font-semibold tabular-nums sm:text-xl">{{ currency.format(line.totalCents / 100) }}</span>
        </li>
      </ol>
    </section>
    <section v-else class="grid min-h-0 flex-1 place-content-center gap-2 rounded-xl border border-neutral-200 bg-surface p-3 text-center" role="status">
      <template v-if="snapshot?.phase === 'complete'">
        <span class="mx-auto grid size-14 place-items-center rounded-full bg-success-50 text-success-800">
          <svg class="size-9" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
        </span>
        <strong class="text-2xl text-success-800 sm:text-4xl">{{ t('pos.display_complete') }}</strong>
      </template>
      <strong v-else-if="snapshot" class="text-2xl text-primary-800 sm:text-4xl">{{ t('pos.display_ready') }}</strong>
      <strong v-else class="text-xl text-neutral-700 sm:text-3xl">
        {{ t(!hasBinding ? 'pos.display_open_from_register' : disconnected ? 'pos.display_disconnected' : 'pos.display_connecting') }}
      </strong>
    </section>

    <div v-if="snapshot && snapshot.phase !== 'idle'" aria-live="polite"
      class="pos-display-total flex shrink-0 flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5 rounded-xl border px-3 py-2 sm:px-6 sm:py-4"
      :class="snapshot.phase === 'complete' ? 'border-success-200 bg-success-50 text-success-800' : 'border-primary-200 bg-primary-50 text-primary-900'">
      <span class="text-sm font-bold sm:text-xl">{{ t(snapshot.phase === 'complete' ? 'pos.display_paid' : snapshot.phase === 'payment' ? 'pos.display_wait_payment' : 'pos.total') }}</span>
      <strong class="ms-auto text-right font-bold tabular-nums">{{ currency.format(snapshot.totalCents / 100) }}</strong>
    </div>
  </PosPairedDisplayShell>
</template>

<style scoped>
.pos-display-total strong {
  max-width: 100%;
  overflow-wrap: anywhere;
  font-size: clamp(1.7rem, 5vw, 3.5rem);
  line-height: 1.15;
}
</style>
