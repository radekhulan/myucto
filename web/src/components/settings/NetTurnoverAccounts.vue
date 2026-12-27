<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'

const props = defineProps<{ options: { code: string; name: string }[] }>()
const selected = defineModel<string[]>({ default: () => [] })
const filter = ref('')
const { t } = useI18n()
const visible = computed(() => {
  const term = filter.value.trim().toLocaleLowerCase()
  const options = new Map(props.options.map(a => [a.code, a.name]))
  const codes = new Set([...options.keys(), ...selected.value])
  return [...codes].map(code => ({ code, name: options.get(code) ?? '' }))
    .filter(a => !term || a.code.includes(term) || a.name.toLocaleLowerCase().includes(term))
})
</script>

<template>
  <details class="mt-3 border-t border-neutral-200 pt-3" data-test="common-turnover-accounts">
    <summary class="cursor-pointer text-sm font-medium">
      {{ t('settings.net_turnover.accounts') }}
      <span v-if="selected.length" class="ml-1 font-mono text-primary-700">{{ selected.join(', ') }}</span>
    </summary>
    <p class="mt-2 text-xs text-neutral-500">{{ t('settings.net_turnover.accounts_hint') }}</p>
    <input v-model="filter" type="search" class="mt-3 mb-2 w-full max-w-sm rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm"
      :placeholder="t('settings.net_turnover.find')" :aria-label="t('settings.net_turnover.find')" />
    <div class="grid max-h-56 gap-2 overflow-auto text-sm md:grid-cols-2">
      <label v-for="account in visible" :key="account.code" class="flex items-start gap-2">
        <input v-model="selected" type="checkbox" class="mt-1" :value="account.code" />
        <span><span class="font-mono">{{ account.code }}</span> {{ account.name }}</span>
      </label>
      <p v-if="!visible.length" class="text-neutral-500">{{ t('settings.net_turnover.empty') }}</p>
    </div>
  </details>
</template>
