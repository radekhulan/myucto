<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { btnFilled, btnOutline, ICONS, type ActionIcon } from '@/components/ui/buttonStyles'

/**
 * Postup založení agendy SVJ. Krok je hotový podle dat (ne podle kliknutí), první nehotový krok
 * má plnou primární akci. Akce je buď proklik (`to`), nebo událost `action` s klíčem kroku.
 */
export interface SetupStep { key: string; title: string; help: string; done: boolean; optional?: boolean; action?: string; icon?: ActionIcon; to?: string }
const props = defineProps<{ title: string; steps: SetupStep[] }>()
defineEmits<{ action: [key: string] }>()
const { t } = useI18n()
const expanded = ref(false)
const listId = useId()
const current = computed(() => props.steps.find(step => !step.done && !step.optional)?.key ?? null)
const finished = computed(() => props.steps.filter(step => !step.optional).every(step => step.done))
</script>
<template>
  <section class="rounded-lg border border-neutral-200" data-setup-guide>
    <h2>
      <button type="button" class="flex w-full cursor-pointer items-center gap-3 rounded-lg px-4 py-3 text-left hover:bg-neutral-50"
        :aria-expanded="expanded" :aria-controls="listId" @click="expanded = !expanded">
        <span class="flex-1 font-semibold">{{ title }}</span>
        <span class="flex gap-1" aria-hidden="true">
          <span v-for="step in steps" :key="step.key" class="h-1.5 w-3 rounded-full sm:w-5"
            :class="step.done ? 'bg-success-500' : step.key === current ? 'bg-primary-600' : 'bg-neutral-200'" />
        </span>
        <span class="text-sm font-medium text-primary-700">{{ t(expanded ? 'propertySetup.hideSteps' : 'propertySetup.allSteps') }}</span>
        <svg class="h-4 w-4 shrink-0 text-primary-700" :class="{ 'rotate-180': expanded }" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevron" /></svg>
      </button>
    </h2>
    <p v-if="finished" class="px-4 pb-3 text-sm text-success-600">{{ t('propertySetup.allDone') }}</p>
    <ol :id="listId">
      <li v-for="(step, index) in steps" v-show="expanded || step.key === current" :key="step.key" :data-step="step.key"
        :aria-current="step.key === current ? 'step' : undefined"
        class="flex flex-wrap items-center gap-3 border-t border-neutral-200 px-4 py-3 last:rounded-b-lg"
        :class="{ 'bg-primary-50/50': step.key === current }">
        <span class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-sm font-semibold" :class="step.done ? 'bg-success-600 text-white' : step.key === current ? 'bg-primary-600 text-white' : 'bg-neutral-200 text-neutral-600'">
          <svg v-if="step.done" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path :d="ICONS.check" /></svg><template v-else>{{ index + 1 }}</template>
        </span>
        <div class="min-w-0 flex-auto basis-48"><p class="text-sm font-semibold"><span v-if="step.done" class="sr-only">{{ t('propertySetup.allDone') }} </span>{{ step.title }}<span v-if="step.optional" class="ml-2 text-xs font-normal text-neutral-500">{{ t('propertySetup.optional') }}</span></p><p class="text-sm text-neutral-500">{{ step.help }}</p></div>
        <template v-if="step.action">
          <RouterLink v-if="step.to" :to="step.to" :class="[step.key === current ? btnFilled('primary') : btnOutline(step.done ? 'neutral' : 'primary'), 'whitespace-nowrap']"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS[step.icon ?? 'link']" /></svg>{{ step.action }}</RouterLink>
          <button v-else type="button" :class="[step.key === current ? btnFilled('primary') : btnOutline(step.done ? 'neutral' : 'primary'), 'whitespace-nowrap']" @click="$emit('action', step.key)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS[step.icon ?? 'plus']" /></svg>{{ step.action }}</button>
        </template>
      </li>
    </ol>
  </section>
</template>
