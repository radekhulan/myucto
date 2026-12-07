<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import type { EntityCategory } from '@/api/accounting'

// Kategorie účetní jednotky stojí na nepotvrzeném nebo rozporném počtu zaměstnanců:
// upozornění s proklikem do nastavení uzávěrky, kde jde údaj období potvrdit.
defineProps<{ category: EntityCategory; periodId: number | string | null | undefined }>()
const { t } = useI18n()
</script>

<template>
  <p v-if="category.employees_warning" class="mb-3 rounded-md border border-warning-500/30 bg-warning-50 px-3 py-2 text-xs text-warning-700" data-test="entity-category-employees-notice">
    {{ category.employees_source === 'payroll'
      ? t('accounting.closing.settings.avg_employees_period.notice_unconfirmed')
      : t('accounting.closing.settings.avg_employees_period.notice_mismatch') }}
    <RouterLink :to="{ path: '/accounting/periods', query: { settings: 'employees', period_id: periodId ? String(periodId) : undefined } }"
      class="underline font-medium ml-1">{{ t('accounting.closing.settings.avg_employees_period.notice_link') }}</RouterLink>
  </p>
</template>
