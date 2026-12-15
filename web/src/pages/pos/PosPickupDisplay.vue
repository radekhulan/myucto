<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import PosPairedDisplayShell from './PosPairedDisplayShell.vue'
import { readPosPickupSnapshot } from './posPickupDisplayProtocol'
import { usePosDisplayReceiver } from './usePosDisplayReceiver'

const { t } = useI18n()
const { snapshot, hasBinding, disconnected } = usePosDisplayReceiver('pickup', readPosPickupSnapshot)
const sections = ['waiting', 'ready'] as const
</script>

<template>
  <PosPairedDisplayShell :title="t('pos.pickup.title')">
    <div v-if="snapshot?.available" class="pickup-columns grid min-h-0 flex-1 gap-3">
      <section v-for="name in sections" :key="name" class="flex min-h-0 min-w-0 flex-col overflow-hidden rounded-xl border bg-surface"
        :class="name === 'ready' ? 'border-success-200' : 'border-neutral-200'" :aria-label="t('pos.pickup.' + name)">
        <h2 class="shrink-0 rounded-t-xl px-3 py-2 text-lg font-bold sm:px-5 sm:py-3 sm:text-2xl"
          :class="name === 'ready' ? 'bg-success-50 text-success-900' : 'bg-primary-50 text-primary-900'">
          {{ t('pos.pickup.' + name) }}
        </h2>
        <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain p-2 sm:p-4" tabindex="0" :aria-label="t('pos.pickup.' + name)">
          <ul v-if="snapshot[name].length" class="pickup-numbers grid min-w-0 gap-2" aria-live="polite">
            <li v-for="ticket in snapshot[name]" :key="ticket" class="pickup-ticket min-w-0 rounded-lg border px-1.5 py-1 text-center font-bold tabular-nums"
              :class="name === 'ready' ? 'border-success-200 bg-success-50 text-success-900' : 'border-neutral-200 bg-neutral-50 text-neutral-800'">
              <span :style="{ '--digits': String(ticket).length }">{{ ticket }}</span>
            </li>
          </ul>
        </div>
      </section>
    </div>
    <div v-else class="grid min-h-0 flex-1 place-content-center rounded-xl border border-neutral-200 bg-surface p-3 text-center"
      role="status">
      <strong class="text-xl text-neutral-700 sm:text-3xl">
        {{ t(!hasBinding ? 'pos.pickup.open_from_kitchen'
          : disconnected ? 'pos.display_disconnected'
          : snapshot ? 'pos.pickup.unavailable' : 'pos.display_connecting') }}
      </strong>
    </div>
  </PosPairedDisplayShell>
</template>

<style scoped>
.pickup-columns { grid-template-rows: repeat(2, minmax(0, 1fr)); }
.pickup-numbers { grid-template-columns: repeat(auto-fill, minmax(min(100%, 3.75rem), 1fr)); }
.pickup-ticket { container-type: inline-size; }
.pickup-ticket span {
  white-space: nowrap;
  font-size: clamp(1.05rem, 3.2vw, 2rem);
  font-size: min(clamp(1.05rem, 3.2vw, 2rem), calc(150cqi / var(--digits)));
}
@media (min-width: 550px) {
  .pickup-columns {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    grid-template-rows: minmax(0, 1fr);
  }
  .pickup-numbers { grid-template-columns: repeat(auto-fill, minmax(min(100%, 5rem), 1fr)); }
}
</style>
