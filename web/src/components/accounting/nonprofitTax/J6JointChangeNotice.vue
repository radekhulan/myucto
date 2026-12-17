<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import type { J6JointChange, J6JointLineState } from '@/api/nonprofitTaxJ6Types'
import { journalEntryLink } from '@/utils/journalSourceLink'
import { dateLabel } from './j6Labels'

/**
 * Řádek společné alokace, který v deníku nesouhlasí s alokací (409 nonprofit_tax_joint_changed s `error.joint`):
 * alokace a zdrojový zápis čitelně, odkazy na zápis a alokaci a u zdroje přeúčtovaného na jiný účet odkaz na
 * přeúčtování zpět (jediná náprava, kterou podklady dovolí na témže řádku).
 */
const props = defineProps<{ joint: J6JointChange }>()
const { t, locale } = useI18n()

const money = (amount: string) => new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(Number(amount))
const state = (line: J6JointLineState) => t('nonprofitTaxJ6.jointChange.line', {
  account: line.account_code, side: t('nonprofitTaxJ6.jointChange.sides.' + line.side), amount: money(line.amount),
})
const allocation = computed(() => t('nonprofitTaxJ6.jointChange.allocation', {
  date: dateLabel(locale.value, props.joint.allocation_date), reason: props.joint.allocation_reason,
}) + (props.joint.cancellation_date ? t('nonprofitTaxJ6.jointChange.cancelled', { date: dateLabel(locale.value, props.joint.cancellation_date) }) : ''))
const entry = computed(() => t(props.joint.role === 'source' ? 'nonprofitTaxJ6.jointChange.sourceEntry' : 'nonprofitTaxJ6.jointChange.allocationEntry', {
  label: props.joint.document_label ?? t('nonprofitTaxJ6.jointChange.noLabel'),
  date: props.joint.entry_date ? dateLabel(locale.value, props.joint.entry_date) : '—',
}))
const rebookLink = computed(() => props.joint.remedy === 'rebook' && props.joint.actual && props.joint.entry_date
  ? { name: 'accounting-journal-rebook', query: { from_account: props.joint.actual.account_code, to_account: props.joint.expected.account_code,
      date_from: props.joint.entry_date, date_to: props.joint.entry_date } }
  : null)
</script>

<template>
  <div class="rounded-lg border border-danger-300 bg-surface p-4 space-y-2 text-sm" data-test="joint-change">
    <p class="font-medium">{{ allocation }}</p>
    <p>{{ entry }}</p>
    <p>{{ t('nonprofitTaxJ6.jointChange.expected') }}: {{ state(joint.expected) }}</p>
    <p v-if="joint.actual">{{ t('nonprofitTaxJ6.jointChange.actual') }}: {{ state(joint.actual) }}</p>
    <p v-else>{{ t('nonprofitTaxJ6.jointChange.missing') }}</p>
    <div class="flex flex-wrap gap-x-4 gap-y-1">
      <RouterLink v-if="rebookLink" :to="rebookLink" data-test="joint-change-rebook" class="text-xs font-medium text-primary-600 hover:underline whitespace-nowrap">
        {{ t('nonprofitTaxJ6.jointChange.rebook', { account: joint.expected.account_code }) }} →
      </RouterLink>
      <RouterLink v-if="joint.entry_id" :to="journalEntryLink(joint.entry_id)" data-test="joint-change-entry" class="text-xs font-medium text-primary-600 hover:underline whitespace-nowrap">
        {{ t('nonprofitTaxJ6.jointChange.openEntry') }} →
      </RouterLink>
      <RouterLink :to="{ name: 'accounting-joint-allocations', query: { batch: String(joint.batch_id) } }" data-test="joint-change-allocation" class="text-xs font-medium text-primary-600 hover:underline whitespace-nowrap">
        {{ t('nonprofitTaxJ6.jointChange.openAllocation') }} →
      </RouterLink>
    </div>
  </div>
</template>
