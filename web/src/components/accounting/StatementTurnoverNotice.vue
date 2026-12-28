<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { formatMoney } from '@/composables/useFormat'
import type { TurnoverConflict } from '@/composables/useStatementPreview'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'
import { fiscalPeriodLabel } from '@/utils/accountingPeriod'

defineProps<{ conflict: TurnoverConflict; inSettings?: boolean }>()
const { t } = useI18n()
const auth = useAuthStore()
</script>

<template>
  <div class="mb-4 rounded-lg border border-warning-500/30 bg-warning-50 p-3 text-sm text-warning-800"
    role="status" data-test="statement-turnover-preview">
    <div class="flex flex-wrap items-start justify-between gap-2">
      <div class="flex-1 min-w-0 basis-72">
        <p class="font-semibold">{{ inSettings ? t('settings.net_turnover.conflict') : t('accounting.turnover_preview.title') }}</p>
        <p class="mt-1">{{ t('accounting.turnover_preview.reason') }}
          <span v-if="conflict.mapping_fiscal_year && conflict.difference != null" class="font-medium">
            {{ t('accounting.turnover_preview.difference', { year: fiscalPeriodLabel(conflict.mapping_fiscal_year), amount: formatMoney(conflict.difference) }) }}
          </span>
        </p>
        <p class="mt-1">{{ inSettings ? t('settings.net_turnover.fix') : t('accounting.turnover_preview.export') }}</p>
      </div>
      <RouterLink v-if="!inSettings && !auth.isClientRole && auth.canWrite('settings.company.write')"
        :to="'/admin/settings?tab=accounting' + (conflict.mapping_period_id ? '&turnover_period_id=' + conflict.mapping_period_id : '') + '#net-turnover'"
        :class="btnOutlineSm('warning')" class="whitespace-nowrap">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
        {{ t('accounting.turnover_preview.settings') }}
      </RouterLink>
      <p v-else-if="!inSettings" class="text-xs">{{ t('accounting.turnover_preview.ask_admin') }}</p>
    </div>
    <div v-if="conflict.accounts?.length" class="mt-3 overflow-auto max-h-60 rounded-md border border-warning-500/20">
      <table class="w-full text-xs text-left">
        <thead class="sticky top-0 bg-warning-50">
          <tr>
            <th class="px-3 py-2">{{ t('accounting.balance_sheet.acc_col_account') }}</th>
            <th class="px-3 py-2 text-right">{{ t('accounting.turnover_preview.nature') }}</th>
            <th class="px-3 py-2 text-right">{{ t('accounting.turnover_preview.purpose') }}</th>
            <th class="px-3 py-2">{{ t('accounting.turnover_preview.issue') }}</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-warning-500/20 bg-surface text-neutral-800">
          <tr v-for="account in conflict.accounts" :key="account.account_code">
            <td class="px-3 py-1.5"><span class="font-mono font-medium">{{ account.account_code }}</span> {{ account.name }}</td>
            <td class="px-3 py-1.5 font-mono text-right whitespace-nowrap">{{ formatMoney(account.nature_amount) }}</td>
            <td class="px-3 py-1.5 font-mono text-right whitespace-nowrap">{{ formatMoney(account.purpose_amount) }}</td>
            <td class="px-3 py-1.5"><p v-for="issue in account.issues" :key="issue">{{ t(`checks.issue.${issue}`) }}</p></td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
