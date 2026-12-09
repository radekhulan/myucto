<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { automationApi } from '@/api/automation'
const props = defineProps<{ supplierId: number }>()
const { t } = useI18n()
const scopes = ['daily', 'month_end', 'vat_return'] as const
const scope = ref<string>('daily')
const items = ref<Array<{ key: string; ok: boolean; count: number; link: { route: string; query: Record<string,string> } }>>([])
async function load() { items.value = (await automationApi.checklist(scope.value, props.supplierId)).items }
function choose(value: string) { scope.value = value; void load() }
onMounted(load)
</script>
<template><div class="space-y-4"><div role="tablist" class="flex gap-1 overflow-x-auto border-b border-neutral-200"><button v-for="s in scopes" :key="s" type="button" role="tab" :aria-selected="scope===s" class="inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap border-b-2 px-4 py-2 text-sm transition" :class="scope===s ? 'border-primary-600 font-medium text-primary-700' : 'border-transparent text-neutral-600 hover:text-neutral-900'" @click="choose(s)">{{ t(`automation.checklist.scope_${s}`) }}</button></div><div class="rounded-lg border border-neutral-200 bg-surface divide-y divide-neutral-200"><RouterLink v-for="item in items" :key="item.key" :to="{ path: item.link.route, query: item.link.query }" class="flex items-center justify-between gap-3 p-4 hover:bg-neutral-50"><span><span class="mr-2">{{ item.ok ? '✓' : '✕' }}</span>{{ t(`automation.checklist.${item.key}`) }}</span><strong :class="item.ok?'text-success-600':'text-danger-500'">{{ item.count }}</strong></RouterLink></div></div></template>
