<script setup lang="ts">
import { useI18n } from 'vue-i18n'
const { t, te } = useI18n()
defineProps<{ status: string }>()

const colors: Record<string, string> = {
  draft: 'bg-neutral-100 text-neutral-700',
  pending: 'bg-warning-50 text-warning-800',
  approved: 'bg-success-50 text-success-700',
  rejected: 'bg-danger-50 text-danger-700',
  blocked: 'bg-danger-50 text-danger-700',
  returned: 'bg-warning-50 text-warning-800',
  closed: 'bg-neutral-100 text-neutral-700',
  cancelled: 'bg-neutral-100 text-neutral-700',
}
</script>

<template>
  <span class="inline-flex whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium"
    :class="colors[status] ?? colors.draft">
    {{ te(`procurement.status.${status}`) ? t(`procurement.status.${status}`) : status }}
  </span>
</template>
