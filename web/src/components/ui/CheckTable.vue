<script setup lang="ts" generic="R extends CheckTableRow">
import { useI18n } from 'vue-i18n'
import StatusBadge, { type StatusTone } from './StatusBadge.vue'
/**
 * Výsledky kontrol: závažnost, kontrola a hodnota jako kontrola předpokladů uzávěrky (PeriodClosing.vue).
 * Vysvětlení a opravu dá volající do slotu `value`. Na telefonu jsou řádky pod sebou, aby se hodnota nemačkala do sloupce.
 */
export type CheckSeverity = 'ok' | 'error' | 'warning' | 'info' | 'pending'
export interface CheckTableRow { key: string; label: string; severity: CheckSeverity }
defineProps<{ rows: R[] }>()
defineSlots<{ value(props: { row: R }): unknown }>()
const { t } = useI18n()
const TONES: Record<CheckSeverity, StatusTone> = { ok: 'success', error: 'danger', warning: 'warning', info: 'neutral', pending: 'neutral' }
</script>

<template>
  <table class="w-full text-sm max-sm:block">
    <thead class="bg-neutral-50 text-xs uppercase tracking-wide text-neutral-500 max-sm:hidden">
      <tr>
        <th class="w-28 px-3 py-2 text-left font-medium">{{ t('accounting.closing.precheck_severity') }}</th>
        <th class="w-1/3 px-3 py-2 text-left font-medium">{{ t('accounting.closing.precheck_check') }}</th>
        <th class="px-3 py-2 text-left font-medium">{{ t('accounting.closing.precheck_value') }}</th>
      </tr>
    </thead>
    <tbody class="divide-y divide-neutral-100 max-sm:block">
      <tr v-for="row in rows" :key="row.key" :data-check="row.key" :data-severity="row.severity" class="align-top max-sm:block max-sm:py-2">
        <td class="px-3 py-1.5 max-sm:block"><StatusBadge :tone="TONES[row.severity]">{{ t(`accounting.closing.severity.${row.severity}`) }}</StatusBadge></td>
        <td class="px-3 py-1.5 max-sm:block max-sm:font-medium">{{ row.label }}</td>
        <td class="break-words px-3 py-1.5 max-sm:block max-sm:empty:hidden"><slot name="value" :row="row" /></td>
      </tr>
    </tbody>
  </table>
</template>
