<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ApprovalPlanIssue, ApprovalRun } from '@/api/purchaseApprovalWorkflow'
import type { PurchaseApprovalRow } from '@/api/purchaseApprovals'
import ApprovalStatusBadge from '@/components/purchase/ApprovalStatusBadge.vue'
import { formatDateTime } from '@/composables/useFormat'

const props = defineProps<{ runs: ApprovalRun[]; rows: PurchaseApprovalRow[] }>()
const { t, te } = useI18n()
const rowsByGroup = computed(() => {
  const grouped = new Map<number, PurchaseApprovalRow[]>()
  for (const row of props.rows) {
    if (!row.workflow_group_id) continue
    const actors = grouped.get(row.workflow_group_id) ?? []
    actors.push(row)
    grouped.set(row.workflow_group_id, actors)
  }
  return grouped
})

function issueLabel(issue: ApprovalPlanIssue, run: ApprovalRun): string {
  const key = `purchase_approval.workflow.issues.${issue.code}`
  const message = te(key) ? t(key) : t('purchase_approval.workflow.issues.generic')
  const title = run.groups.find(group => group.key === issue.key)?.name
  return title ? `${title} · ${message}` : message
}
</script>

<template>
  <section v-if="runs.length" class="space-y-2" data-test="approval-workflow-history">
    <h4 class="text-sm font-semibold">{{ t('purchase_approval.workflow.history') }}</h4>
    <details v-for="(run, index) in runs" :key="run.id" :open="index === 0" class="rounded-md border border-neutral-200">
      <summary class="cursor-pointer rounded-md bg-neutral-50 px-3 py-2 text-sm">
        <span class="font-medium">{{ t('purchase_approval.panel.round', { n: run.round }) }}</span>
        <ApprovalStatusBadge :status="run.status" small class="ml-1.5 align-middle" />
        <span v-if="run.started_at" class="ml-2 text-xs text-neutral-600">{{ formatDateTime(run.started_at) }}</span>
      </summary>
      <ul v-if="run.issues?.length" class="border-t border-warning-300 bg-warning-50 px-3 py-2 text-sm text-warning-800">
        <li v-for="(issue, issueIndex) in run.issues" :key="issueIndex">{{ issueLabel(issue, run) }}</li>
      </ul>
      <ol class="divide-y divide-neutral-100">
        <li v-for="group in run.groups" :key="group.id" class="p-3 text-sm space-y-1.5">
          <header class="flex flex-wrap items-center gap-2">
            <span class="text-xs text-neutral-600">{{ t('purchase_approval.workflow.step_number', { n: group.stage + 1 }) }}</span>
            <span class="font-semibold">{{ group.name }}</span>
            <ApprovalStatusBadge :status="group.status" small />
            <span v-if="group.reused_from_group_id" class="text-xs text-neutral-600">{{ t('purchase_approval.workflow.reused') }}</span>
          </header>
          <p class="text-xs text-neutral-600">
            <template v-if="group.rule_name">{{ group.rule_name }} · </template>
            <template v-if="group.dimension_name">{{ group.dimension_name }} · </template>
            {{ t(`purchase_approval.workflow.mode_${group.mode}`) }}
          </p>
          <ul class="space-y-1">
            <li v-for="row in rowsByGroup.get(group.id) ?? []" :key="row.id" class="rounded bg-neutral-50 p-1.5">
              <div class="flex flex-wrap items-center gap-2">
                <span>{{ row.approver.name }}</span>
                <ApprovalStatusBadge :status="row.status" small />
                <span v-if="row.decided_at" class="text-xs text-neutral-600">{{ formatDateTime(row.decided_at) }}</span>
                <span v-if="row.decided_via" class="text-xs text-neutral-600">{{ t(`purchase_approval.via.${row.decided_via}`) }}</span>
              </div>
              <p v-if="row.comment" class="whitespace-pre-wrap break-words text-neutral-700">{{ row.comment }}</p>
            </li>
            <li v-if="!rowsByGroup.has(group.id) && group.participants.length" class="text-neutral-700">
              {{ group.participants.map(participant => participant.name).join(', ') }}
            </li>
          </ul>
        </li>
      </ol>
    </details>
  </section>
</template>
