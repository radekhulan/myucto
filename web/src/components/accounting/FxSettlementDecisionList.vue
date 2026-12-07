<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { closingApi, type FxSettlementDecision } from '@/api/closing'
import { apiErrorMessage } from '@/api/errors'
import { formatMoney, formatDate } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { ICONS, btnFilledSm } from '@/components/ui/buttonStyles'

const props = defineProps<{ decisions: FxSettlementDecision[]; periodId: number; canRevoke: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const toast = useToast()

async function revoke(d: FxSettlementDecision) {
  if (!confirm(t('accounting.closing.fx.decisions.revoke_confirm'))) return
  try {
    await closingApi.fxRevokeDecision(props.periodId, d.id)
    toast.success(t('accounting.closing.fx.decisions.revoked'))
    emit('changed')
  } catch (e: any) {
    toast.error(apiErrorMessage(e))
  }
}
</script>

<template>
  <details v-if="decisions.length" class="rounded-lg border border-neutral-200 bg-surface" data-testid="fx-decisions">
    <summary class="cursor-pointer px-3 py-2 text-sm font-medium text-neutral-700">
      {{ t('accounting.closing.fx.decisions.title', { count: decisions.length }) }}
    </summary>
    <p class="px-3 text-xs text-neutral-500">{{ t('accounting.closing.fx.decisions.hint') }}</p>
    <div class="overflow-x-auto max-h-96 overflow-y-auto mt-2">
      <table class="w-full text-sm">
        <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide sticky top-0">
          <tr>
            <th class="px-3 py-2 text-left font-medium">{{ t('accounting.closing.fx.col_document') }}</th>
            <th class="px-3 py-2 text-left font-medium">{{ t('accounting.closing.fx.decisions.col_decision') }}</th>
            <th class="px-3 py-2 text-right font-medium">{{ t('accounting.closing.fx.unproven.col_ledger') }}</th>
            <th class="px-3 py-2 text-left font-medium">{{ t('accounting.closing.fx.decisions.col_reason') }}</th>
            <th v-if="canRevoke" class="px-3 py-2"></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-neutral-100">
          <tr v-for="d in decisions" :key="d.id" class="align-top">
            <td class="px-3 py-1.5">
              <RouterLink :to="{ name: d.doc_type === 'invoice' ? 'invoice-detail' : 'purchase-invoice-detail', params: { id: d.doc_id } }" class="text-primary-700 hover:underline">
                {{ t(`accounting.closing.fx.doc_type.${d.doc_type}`) }} {{ d.proof?.doc_no || `#${d.doc_id}` }}
              </RouterLink>
              <div class="text-xs text-neutral-500">{{ d.account_code }} · {{ d.currency_code }}</div>
            </td>
            <td class="px-3 py-1.5 whitespace-nowrap">{{ t(`accounting.closing.fx.decisions.kind.${d.decision}`) }}</td>
            <td class="px-3 py-1.5 text-right font-mono text-xs whitespace-nowrap">
              <template v-if="d.decision === 'ledger' && d.proof?.remaining_foreign !== undefined">
                {{ formatMoney(d.proof.remaining_foreign, d.currency_code) }} / {{ formatMoney(d.proof.booked_czk) }}
              </template>
            </td>
            <td class="px-3 py-1.5 text-xs text-neutral-600">
              {{ d.reason }}
              <div class="text-neutral-400">{{ d.created_by_name }} · {{ formatDate(d.created_at) }}</div>
            </td>
            <td v-if="canRevoke" class="px-3 py-1.5">
              <button type="button" class="whitespace-nowrap inline-flex items-center gap-1" :class="btnFilledSm('danger')" @click="revoke(d)">
                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
                {{ t('accounting.closing.fx.decisions.revoke') }}
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </details>
</template>
