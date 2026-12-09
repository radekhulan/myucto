<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAutomationStore } from '@/stores/automation'
import { useSupplierStore } from '@/stores/supplier'
import { useSupplierSwitch } from '@/composables/useSupplierSwitch'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'

/** Přehled automatizace všech firem kanceláře, ke kterým má uživatel přístup (účetnictví). */
const { t } = useI18n()
const store = useAutomationStore()
const suppliers = useSupplierStore()
const { switchTo } = useSupplierSwitch()

const rows = computed(() => [...(store.counts?.per_supplier ?? [])]
  .map(row => ({ ...row, open: row.pending + row.needs_input + (row.unevaluated ?? 0) }))
  .sort((a, b) => b.open - a.open || a.supplier_name.localeCompare(b.supplier_name)))

function open(supplierId: number) {
  if (supplierId !== suppliers.currentSupplierId) void switchTo(supplierId, '/automation?tab=pending')
}
</script>

<template>
  <details v-if="rows.length > 1" class="rounded-lg border border-neutral-200 bg-surface" data-test="practice-overview">
    <summary class="cursor-pointer px-4 py-3 text-sm font-medium text-neutral-700">{{ t('automation.practice.title', { n: rows.length }) }}</summary>
    <div class="overflow-x-auto border-t border-neutral-200">
      <table class="w-full text-sm">
        <thead class="bg-neutral-50 text-xs uppercase tracking-wide text-neutral-500">
          <tr>
            <th class="px-3 py-2 text-left font-medium">{{ t('automation.practice.company') }}</th>
            <th class="px-3 py-2 text-right font-medium">{{ t('automation.practice.pending') }}</th>
            <th class="px-3 py-2 text-right font-medium">{{ t('automation.practice.needs_input') }}</th>
            <th class="px-3 py-2 text-right font-medium">{{ t('automation.practice.unevaluated') }}</th>
            <th class="px-3 py-2 text-right font-medium">{{ t('automation.practice.recommendations') }}</th>
            <th class="px-3 py-2"></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.supplier_id" class="border-t border-neutral-100" :class="row.supplier_id === suppliers.currentSupplierId ? 'bg-primary-50/50' : ''">
            <td class="px-3 py-2">{{ row.supplier_name }}</td>
            <td class="px-3 py-2 text-right tabular-nums">{{ row.pending }}</td>
            <td class="px-3 py-2 text-right tabular-nums" :class="row.needs_input ? 'text-danger-600' : ''">{{ row.needs_input }}</td>
            <td class="px-3 py-2 text-right tabular-nums" :class="row.unevaluated ? 'text-warning-700' : ''">{{ row.unevaluated ?? 0 }}</td>
            <td class="px-3 py-2 text-right tabular-nums">{{ t('automation.practice.recommendations_value', { good: row.recommendations_good ?? 0, total: row.recommendations ?? 0 }) }}</td>
            <td class="px-3 py-2 text-right">
              <span v-if="row.supplier_id === suppliers.currentSupplierId" class="text-xs text-primary-700">{{ t('automation.practice.current') }}</span>
              <button v-else type="button" :class="btnOutline('primary')" :data-test="`practice-open-${row.supplier_id}`" @click="open(row.supplier_id)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.swap" /></svg>{{ t('automation.practice.open') }}</button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </details>
</template>
