<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ApprovalPlan, ApprovalPlanGroup, ApprovalPlanIssue } from '@/api/purchaseApprovalWorkflow'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { ICONS } from '@/components/ui/buttonStyles'

const props = defineProps<{ plan: ApprovalPlan }>()
const { t, te } = useI18n()

const stages = computed(() => {
  const grouped = new Map<number, ApprovalPlanGroup[]>()
  for (const group of props.plan.groups) {
    const stage = grouped.get(group.stage) ?? []
    stage.push(group)
    grouped.set(group.stage, stage)
  }
  return [...grouped.entries()].sort((a, b) => a[0] - b[0])
})

function issueLabel(issue: ApprovalPlanIssue): string {
  const key = `purchase_approval.workflow.issues.${issue.code}`
  const detail = issue.code === 'self_approval_excluded' ? t('flow_setup.self_approval_excluded')
    : te(key) ? t(key) : t('purchase_approval.workflow.issues.generic')
  const group = props.plan.groups.find(row => row.key === issue.key)
  return group ? `${group.name} · ${detail}` : detail
}

function isDeputy(userId: number, principalIds: number[]): boolean {
  return principalIds.some(id => id !== userId)
}
</script>

<template>
  <div v-if="plan.groups.length || plan.errors.length" class="rounded-md border border-neutral-200 p-3 space-y-3" data-test="approval-workflow-preview">
    <h4 class="flex items-center gap-2 text-sm font-semibold">
      <svg class="h-4 w-4 text-primary-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.eye" /></svg>
      {{ t('purchase_approval.workflow.preview') }}
    </h4>
    <p v-if="plan.managed" class="text-sm text-neutral-600">{{ t(plan.accountant_review ? 'flow_detail.manual' : 'flow_detail.automatic') }}</p>
    <ul v-if="plan.errors.length" class="space-y-1 rounded-md border border-warning-300 bg-warning-50 px-3 py-2 text-sm text-warning-800" role="alert">
      <li v-for="(issue, index) in plan.errors" :key="index">{{ issueLabel(issue) }}</li>
    </ul>
    <ol class="space-y-2">
      <li v-for="[stage, groups] in stages" :key="stage" class="grid gap-1 sm:grid-cols-[5.5rem_1fr]">
        <div class="text-sm font-medium text-neutral-700">{{ t('purchase_approval.workflow.step_number', { n: stage + 1 }) }}</div>
        <ul class="grid gap-2" :class="{ 'lg:grid-cols-2': groups.length > 1 }">
          <li v-for="group in groups" :key="group.key" class="rounded-md bg-neutral-50 px-3 py-2 text-sm">
            <div class="flex flex-wrap items-baseline justify-between gap-1">
              <span class="font-semibold">{{ group.name }}</span>
              <span v-if="group.amount_czk !== null" class="font-mono text-neutral-600">{{ formatMoney(group.amount_czk, 'CZK') }}</span>
            </div>
            <div class="text-xs text-neutral-600">
              <template v-if="group.rule_name">{{ group.rule_name }} · </template>
              <template v-if="group.dimension_name">{{ group.dimension_name }} · </template>
              {{ t(`purchase_approval.workflow.mode_${group.mode}`) }}
            </div>
            <ul v-if="group.participants.length" class="mt-1 flex flex-wrap gap-1.5">
              <li v-for="actor in group.participants" :key="actor.user_id" class="rounded-md border border-neutral-200 bg-surface px-2 py-0.5">
                {{ actor.name }}
                <span v-if="isDeputy(actor.user_id, actor.principal_user_ids)" class="text-xs text-neutral-500">
                  · {{ actor.valid_until ? t('purchase_approval.workflow.deputy_until', { date: formatDate(actor.valid_until) })
                    : t('purchase_approval.workflow.deputy') }}
                </span>
              </li>
            </ul>
          </li>
        </ul>
      </li>
    </ol>
  </div>
</template>
