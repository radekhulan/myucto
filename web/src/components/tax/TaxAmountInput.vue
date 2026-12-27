<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, useId, watch } from 'vue'

/** Číselné pole přiznání s hláškou u pole. Text, který prohlížeč nepřečte jako číslo, hlásí událostí: hodnota pole je pak prázdná a uložila by se nula. */
defineOptions({ inheritAttrs: false })
defineProps<{ error?: string; small?: boolean; form?: boolean }>()
const emit = defineEmits<{ unreadable: [value: boolean] }>()
// Prázdné pole dá prázdný řetězec i tam, kde rodič drží číslo, stejně jako `v-model.number` na holém poli.
const model = defineModel<any>()
const input = ref<HTMLInputElement | null>(null)
const errorId = useId()

function track() {
  emit('unreadable', !!input.value?.validity.badInput)
}
/** Vue po opuštění pole přepíše jeho obsah načtenou hodnotou, nečitelný text by tím zmizel. */
function keepUnreadable(event: Event) {
  if (input.value?.validity.badInput) event.stopImmediatePropagation()
}
// Částku může dosadit i tlačítko (návrh ztráty, dary z účtu 543); nečitelný text tím zmizí.
watch(model, () => { void nextTick(track) })
// Odebraný řádek nesmí nechat stránku rozepsanou.
onBeforeUnmount(() => { if (input.value?.validity.badInput) emit('unreadable', false) })
</script>

<template>
  <input ref="input" v-bind="$attrs" v-model.number="model" type="number" @input="track" @change.capture="keepUnreadable"
    :class="[form ? 'form-input w-full' : ['mt-1 w-full px-2 border rounded-md', small ? 'h-8 text-sm' : 'h-9'], error ? 'border-danger-500!' : form ? '' : 'border-neutral-300']"
    :aria-invalid="!!error" :aria-describedby="error ? errorId : undefined" />
  <span v-if="error" :id="errorId" class="block text-xs text-danger-500 mt-0.5" data-testid="amount-error">{{ error }}</span>
</template>
