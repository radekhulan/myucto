<script setup lang="ts">
import { onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { useDimensions } from '@/composables/useDimensions'
import type { FundingCondition, FundingConditions } from '@/api/nonprofitFundingWork'

/** Podmínky zdroje slovy: „Náklady akce: Tábor · Hrazeno ze zdroje: Středisko A“. */
defineProps<{ conditions: FundingConditions }>()
const { t } = useI18n()
const dims = useDimensions()
onMounted(() => { void dims.load() })
function names(items: FundingCondition[]) {
 return items.map(c => { const v = dims.valueById.value.get(c.value_id); return v ? dims.labelOf(v) : t('nonprofitFunding.dim.unknownValue') }).join(' + ')
}
</script>

<template>
 <p class="mt-0.5 text-sm text-neutral-500" data-field="source-conditions">{{ t('nonprofitFunding.dim.action') }}: {{ names(conditions.action) }}<template v-if="conditions.funded.length"> · {{ t('nonprofitFunding.dim.funded') }}: {{ names(conditions.funded) }}</template></p>
</template>
