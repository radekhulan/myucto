<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { btnOutline } from '@/components/ui/buttonStyles'
import { formInput } from '@/components/ui/formStyles'
import { moneyInput } from './posModel'

const props = defineProps<{ disabled?: boolean }>()
const amount = defineModel<string>({ default: '' })
const { t } = useI18n()
const id = useId()
const expanded = ref(false)
const input = ref<HTMLInputElement>()
const visible = computed(() => expanded.value || amount.value.trim() !== '')
const invalid = computed(() => amount.value.trim() !== '' && moneyInput(amount.value) === null)

async function show() {
  expanded.value = true
  await nextTick()
  input.value?.focus()
}
</script>

<template>
  <div class="space-y-1">
    <button v-if="!visible" type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="props.disabled" @click="show">
      {{ t('pos.staff_cash_tip.add') }}
    </button>
    <template v-else>
      <label :for="id" class="block text-sm">{{ t('pos.staff_cash_tip.label') }}</label>
      <input :id="id" ref="input" v-model="amount" type="text" inputmode="decimal" autocomplete="off"
        :class="[formInput, 'min-h-11 tabular-nums']" :disabled="props.disabled" :aria-invalid="invalid"
        :aria-describedby="invalid ? `${id}-hint ${id}-error` : `${id}-hint`" />
      <p :id="`${id}-hint`" class="text-xs text-neutral-600">{{ t('pos.staff_cash_tip.hint') }}</p>
      <p v-if="invalid" :id="`${id}-error`" class="text-xs text-danger-700">{{ t('pos.staff_cash_tip.invalid') }}</p>
    </template>
  </div>
</template>
