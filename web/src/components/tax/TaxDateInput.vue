<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import DateInput from '@/components/ui/DateInput.vue'

/**
 * Datumové pole přiznání s hláškou u pole. `DateInput` nečitelný text do hodnoty nepošle a uložilo by se předchozí datum.
 * Pole se proto zapíše do sady `unreadable` a stránka uložení odmítne, dokud v sadě něco je.
 */
defineOptions({ inheritAttrs: false })
const props = defineProps<{ unreadable: Set<string> }>()
const model = defineModel<any>()
const { t, locale } = useI18n()
const root = ref<HTMLElement | null>(null)
const id = useId()
const focused = ref(false)
let typed = ''
let hidden = false

const field = () => root.value?.querySelector<HTMLInputElement>('input[type=text]')
// Události bublají, takže `DateInput` má platnost pole už nastavenou.
function track() {
  if (hidden) return
  const input = field()
  if (input?.validity.customError) {
    typed = input.value
    props.unreadable.add(id)
  } else props.unreadable.delete(id)
}
function leave() {
  focused.value = false
  track()
}
// `DateInput` po změně hodnoty zvenčí obnoví platnost až v dalším kroku.
watch(model, () => { void nextTick(() => nextTick(track)) })
// Ve skryté záložce a po změně jazyka `DateInput` nečitelný text nahradí předchozím datem. Vrátí se proto, co uživatel napsal.
function restore() {
  const input = field()
  if (hidden || !input || !props.unreadable.has(id) || input.value === typed) return
  input.value = typed
  input.dispatchEvent(new Event('input', { bubbles: true }))
}
watch(() => locale.value, () => { void nextTick(() => nextTick(restore)) })
let observer: ResizeObserver | null = null
onMounted(() => {
  if (typeof ResizeObserver === 'undefined' || !root.value) return
  observer = new ResizeObserver((entries) => {
    hidden = !entries[entries.length - 1]?.contentRect.width
    restore()
  })
  observer.observe(root.value)
})
onBeforeUnmount(() => {
  observer?.disconnect()
  props.unreadable.delete(id)
})
</script>

<template>
  <div ref="root" @input="track" @change="track" @focusin="focused = true" @focusout="leave">
    <DateInput v-bind="$attrs" v-model="model" :invalid="unreadable.has(id) && !focused" :aria-describedby="unreadable.has(id) && !focused ? id : undefined" />
    <span v-if="unreadable.has(id) && !focused" :id="id" class="block text-xs text-danger-500 mt-0.5" data-testid="date-error">{{ t('common.date_input.invalid') }}</span>
  </div>
</template>
