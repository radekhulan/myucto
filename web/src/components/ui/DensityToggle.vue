<script setup lang="ts">
import { computed, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import type { TablePrefsCtrl } from '@/composables/useTablePrefs'

const props = defineProps<{ ctrl: TablePrefsCtrl; documentAppearance?: boolean; compactTrigger?: boolean }>()
const { t } = useI18n()
const modeId = useId()

const compact = computed(() => props.ctrl.density.value === 'compact')
const label = computed(() => t(props.documentAppearance ? 'common.change_document_appearance' : 'common.density'))
const mode = computed(() => t(compact.value ? 'common.density_compact'
  : props.documentAppearance ? 'common.document_appearance_classic' : 'common.density_comfortable'))

function toggle() {
  props.ctrl.setDensity(compact.value ? 'comfortable' : 'compact')
}
</script>

<template>
  <!-- Wrapper drží fallthrough class z volajících (hidden md:block) — na buttonu by
       display utility přepsala inline-flex a ikona s textem se složily pod sebe. -->
  <div>
  <button
    type="button"
    @click="toggle"
    :aria-pressed="compact"
    :aria-label="label"
    :aria-describedby="documentAppearance ? modeId : undefined"
    :title="documentAppearance ? undefined : mode"
    class="cursor-pointer shrink-0 whitespace-nowrap h-9 px-2.5 inline-flex items-center gap-1.5 rounded-md border border-neutral-300 bg-surface text-sm text-neutral-700 hover:bg-neutral-50 transition-colors"
    :class="[compact ? 'bg-primary-50 text-primary-700 border-primary-200' : '', compactTrigger ? 'max-[375px]:px-2' : '']"
  >
    <svg class="w-4 h-4" :class="{ 'max-sm:hidden': compactTrigger }"
      fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
      <template v-if="compact">
        <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 10h16M4 14h16M4 18h16" />
      </template>
      <template v-else>
        <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
      </template>
    </svg>
    <span :class="compactTrigger ? 'max-sm:hidden' : documentAppearance ? '' : 'hidden lg:inline'">{{ label }}</span>
    <span v-if="compactTrigger" class="sm:hidden">{{ t('common.document_appearance_short') }}</span>
    <span v-if="documentAppearance" :id="modeId" class="border-l border-current/20 pl-1.5 text-xs"
      :class="{ 'max-sm:hidden': compactTrigger }">{{ mode }}</span>
  </button>
  </div>
</template>
