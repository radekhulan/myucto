<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { PeriodRecordDifference } from '@/api/nonprofitTaxPeriodRecords'
import { differenceTexts } from './j6PeriodRecords'

/** V čem se rozhodnutí nebo doložení v konceptu liší od uloženého. */
const props = defineProps<{ items: PeriodRecordDifference[]; cancelled: boolean }>()
const { t, te, locale } = useI18n()
const texts = computed(() => differenceTexts(t, te, locale.value, props.items))
</script>

<template>
  <ul v-if="texts.length" data-test="period-records-differences" class="list-disc space-y-0.5 pl-4 text-xs">
    <li v-for="(item, index) in texts" :key="index" class="whitespace-pre-wrap break-words"><span class="font-medium">{{ item.field }}</span>: {{ t('nonprofitTaxPeriodRecords.differences.' + (props.cancelled ? 'withCancelled' : 'withSaved'), { draft: item.draft, saved: item.saved }) }}<template v-if="item.more"> {{ t('nonprofitTaxPeriodRecords.differences.more') }}</template></li>
  </ul>
  <p v-else data-test="period-records-no-differences" class="text-xs">{{ t('nonprofitTaxPeriodRecords.differences.' + (props.cancelled ? 'noneCancelled' : 'none')) }}</p>
</template>
