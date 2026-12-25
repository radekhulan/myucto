<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
/** Rekapitulace před potvrzením; stojí v kartě formuláře, ke kterému patří. */
const props = defineProps<{ /** Co se potvrzuje, po položkách. */ rows: { key: string; label: string; value: string }[]; busy: boolean; /** Jiný zápis obrazovky běží nebo má neznámý výsledek. */ locked: boolean; uncertain: boolean; canConfirm: boolean; /** Potvrzení je hlavní akce obrazovky. */ primary: boolean }>()
const acknowledged = defineModel<boolean>('acknowledged', { required: true })
const emit = defineEmits<{ confirm: [] }>()
const { t } = useI18n(), root = ref<HTMLElement | null>(null), heading = ref<HTMLElement | null>(null)
// Tlačítko, které rekapitulaci otevřelo, zmizí nebo se během kontroly vypne; bez přesunu by fokus spadl na začátek stránky.
// Píše-li uživatel mezitím v jiném panelu, klávesnici mu nebere.
onMounted(() => {
 root.value?.scrollIntoView?.({ block: 'start', behavior: 'smooth' })
 if (document.hasFocus()) heading.value?.focus({ preventScroll: true })
})
const actions = computed<ActionItem[]>(() => [{ key: 'confirm', label: t(props.uncertain ? 'nonprofitDppo.retry' : 'nonprofitDppo.confirm'), icon: 'check', variant: 'success', tier: props.uncertain || props.primary ? 'primary' : 'secondary', disabled: props.busy || (!props.uncertain && (props.locked || !acknowledged.value)) || !props.canConfirm, run: () => emit('confirm') }])
</script>
<template>
 <section ref="root" class="space-y-3 rounded-lg border border-primary-300 p-4" data-test="confirmation">
  <h3 ref="heading" tabindex="-1" class="font-semibold focus:outline-none">{{ t('nonprofitDppo.review') }}</h3>
  <dl class="space-y-2 text-sm" data-test="recap">
   <div v-for="row in rows" :key="row.key" :data-recap="row.key" class="sm:grid sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)] sm:gap-3"><dt class="text-neutral-500">{{ row.label }}</dt><dd class="break-words">{{ row.value }}</dd></div>
  </dl>
  <div class="flex flex-wrap items-center gap-3"><label class="flex items-start gap-2"><input v-model="acknowledged" data-field="acknowledged" type="checkbox" class="mt-1" :disabled="busy || locked || uncertain" />{{ t('nonprofitDppo.acknowledge') }}</label><ActionBar align-start :actions="actions" /></div>
 </section>
</template>
