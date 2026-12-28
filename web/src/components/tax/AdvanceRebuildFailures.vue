<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import type { AdvanceRebuildFailure, TaxpayerType } from '@/api/taxReturn'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { fiscalPeriodLabel } from '@/utils/accountingPeriod'

/** Roky, jejichž předpisy záloh se po změně rozhodnutí FÚ nepřepočítaly. Zůstává, dokud se přepočet nepovede nebo ho uživatel neskryje. */
defineProps<{ items: AdvanceRebuildFailure[]; type: TaxpayerType; busy: boolean; sourceYear: (year: number) => number }>()
const emit = defineEmits<{ retry: [year: number]; dismiss: [year: number] }>()
const { t } = useI18n()
</script>

<template>
  <section v-if="items.length" role="alert" class="bg-warning-50 border border-warning-500/40 text-warning-800 rounded-lg p-4 mb-4 text-sm" data-testid="advance-rebuild-failures">
    <h2 class="font-semibold">{{ t('taxReturn.advance_rebuild.title') }}</h2>
    <p class="mt-1">{{ t('taxReturn.advance_rebuild.intro') }}</p>
    <ul class="mt-3 space-y-2">
      <li v-for="item in items" :key="item.year" class="border border-warning-500/40 rounded-md p-2.5" :data-testid="`advance-rebuild-${item.year}`">
        <div class="font-medium">{{ t('taxReturn.advance_rebuild.year', { year: fiscalPeriodLabel(item.year) }) }}</div>
        <div>{{ item.message }}</div>
        <div class="mt-2 flex flex-wrap gap-2">
          <button type="button" :disabled="busy" :class="[btnFilled('primary'), 'whitespace-nowrap']" :data-testid="`advance-rebuild-retry-${item.year}`" @click="emit('retry', item.year)">
            <svg aria-hidden="true" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ t('taxReturn.advance_rebuild.retry') }}
          </button>
          <RouterLink v-if="item.code === 'missing_tax_constants'" :to="{ name: 'admin-tax-constants' }" :class="[btnOutline('primary'), 'whitespace-nowrap']" :data-testid="`advance-rebuild-constants-${item.year}`">
            <svg aria-hidden="true" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
            {{ t('taxReturn.advance_rebuild.constants') }}
          </RouterLink>
          <!-- Zálohy roku vycházejí z přiznání za rok předchozí, příčina se proto opravuje tam. -->
          <RouterLink :to="{ query: { type, year: String(sourceYear(item.year)) } }" :class="[btnOutline('neutral'), 'whitespace-nowrap']" :data-testid="`advance-rebuild-return-${item.year}`">
            <svg aria-hidden="true" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
            {{ t('taxReturn.advance_rebuild.open_return', { year: fiscalPeriodLabel(sourceYear(item.year)) }) }}
          </RouterLink>
          <button type="button" :disabled="busy" :class="[btnOutline('neutral'), 'whitespace-nowrap']" :data-testid="`advance-rebuild-dismiss-${item.year}`" @click="emit('dismiss', item.year)">
            <svg aria-hidden="true" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
            {{ t('taxReturn.advance_rebuild.dismiss') }}
          </button>
        </div>
      </li>
    </ul>
  </section>
</template>
