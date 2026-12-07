<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import TabIcon from '@/components/ui/TabIcon.vue'
import { payrollAgendaTabs, type PayrollAgenda } from '@/pages/payroll/payrollNavigation'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

const props = defineProps<{ agenda: PayrollAgenda }>()
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const supplier = useSupplierStore()

const tabs = computed(() => payrollAgendaTabs(props.agenda, router, {
  can: auth.can,
  isSuperadmin: auth.isSuperadmin,
  payrollEnabled: auth.hasPayrollFeatures && supplier.currentSupplier?.payroll_enabled === true,
}, route.query))

const deductionTabs = computed(() => tabs.value.filter(tab => tab.deductions))
const inDeductions = computed(() => deductionTabs.value.some(tab => tab.name === route.name))
const mainTabs = computed(() => {
  const firstDeduction = deductionTabs.value[0]
  return tabs.value.flatMap(tab => {
    if (!tab.deductions) return [tab]
    return tab === firstDeduction ? [{ ...tab, label: 'nav.payroll_deductions', icon: 'deduction' as const }] : []
  })
})

function isCurrent(tab: (typeof tabs.value)[number]): boolean {
  if (tab.label === 'nav.payroll_deductions') return inDeductions.value
  if (tab.name === 'payroll-submissions' && route.name === 'payroll-submissions-tab') return true
  return tab.name === route.name
}

function tabClass(current: boolean): string {
  return current
    ? 'border-payroll-600 font-semibold text-payroll-700'
    : 'border-transparent text-neutral-600 hover:border-neutral-300 hover:text-neutral-900'
}
</script>

<template>
  <div v-if="mainTabs.length > 1 || (inDeductions && deductionTabs.length > 1)" class="mb-4 space-y-2" data-testid="payroll-agenda-tabs">
    <nav v-if="mainTabs.length > 1" :aria-label="t('nav.payroll_agendas')" class="flex flex-wrap gap-1 border-b border-neutral-200">
      <RouterLink
        v-for="tab in mainTabs" :key="tab.name" :to="tab.to.fullPath" data-payroll-agenda-tab
        class="-mb-px inline-flex min-h-9 max-w-full items-center gap-1.5 rounded-t px-2.5 text-sm sm:px-3 border-b-2"
        :class="tabClass(isCurrent(tab))" :aria-current="isCurrent(tab) ? 'page' : undefined"
      >
        <TabIcon :name="tab.icon" />
        <span>{{ t(tab.label) }}</span>
      </RouterLink>
    </nav>
    <nav v-if="inDeductions && deductionTabs.length > 1" :aria-label="t('nav.payroll_deductions')" class="flex flex-wrap gap-1 rounded-lg bg-neutral-50 px-1">
      <RouterLink
        v-for="tab in deductionTabs" :key="tab.name" :to="tab.to.fullPath" data-payroll-agenda-tab
        class="inline-flex min-h-9 max-w-full items-center gap-1.5 rounded-t px-2.5 text-sm sm:px-3 border-b-2"
        :class="tabClass(tab.name === route.name)" :aria-current="tab.name === route.name ? 'page' : undefined"
      >
        <TabIcon :name="tab.icon" />
        <span>{{ t(tab.label) }}</span>
      </RouterLink>
    </nav>
  </div>
</template>
