<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { btnOutline } from '@/components/ui/buttonStyles'
import { useRoute } from 'vue-router'
import { safeReturnPath } from './jmhzFreezeBlockers'

const { t } = useI18n()
const route = useRoute()
const initialReturn = safeReturnPath(route.query.return)
const target = computed(() => route.query.return === undefined ? initialReturn : safeReturnPath(route.query.return))
const label = computed(() => {
  const path = target.value?.split(/[?#]/, 1)[0]
  if (path === '/payroll/quick-inputs') return t('payroll.worked_hours.back_to_quick_input')
  if (path === '/payroll/runs') return t('payroll.people.run_finding.back')
  return t('payroll.jmhz_gate.return_to_jmhz')
})
</script>

<template>
  <div v-if="target" class="flex flex-wrap gap-2" data-test="jmhz-return-bar">
    <RouterLink
      :to="target"
      :class="[btnOutline('primary'), 'whitespace-nowrap']"
      data-test="jmhz-return"
    >
      <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path d="M10 19l-7-7m0 0l7-7m-7 7h18" />
      </svg>
      {{ label }}
    </RouterLink>
  </div>
</template>
